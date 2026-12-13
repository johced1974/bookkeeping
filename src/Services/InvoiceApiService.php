<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Money;
use App\Core\ValidationException;

/**
 * Automatic invoicing for external systems (POST /api/v1/invoices).
 *
 * The external system decides what happens: "issue" numbers and books the invoice, "send" e-mails it.
 * Every invoice has an external_id; the same (source, external_id) is never invoiced twice.
 * The customer is found or created from the data in the call, see resolveCustomer().
 */
final class InvoiceApiService
{
    /**
     * @return array{invoice:array, replay:bool, email_error:?string}
     */
    public static function create(int $tenantId, array $in, ?int $apiKeyId = null): array
    {
        $source = self::source($in);
        $extId = mb_substr(trim(self::str($in['external_id'] ?? '')), 0, 100);
        if ($extId === '') {
            throw new ValidationException('api.inv_external_id');
        }
        $issue = filter_var($in['issue'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $send = filter_var($in['send'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // One call at a time per company and system: a retry that overlaps the first call waits, finds the invoice
        // and neither creates it again nor e-mails it again. It also keeps a new customer from being created twice.
        $lock = 'bk_inv_' . md5($tenantId . '|' . $source);
        if ((int) Db::value('SELECT GET_LOCK(?, 20)', [$lock]) !== 1) {
            throw new ValidationException('api.inv_busy');
        }
        try {
            $id = self::findId($tenantId, $source, $extId);
            $replay = $id !== null;
            if (!$replay) {
                $id = Db::transaction(function () use ($tenantId, $in, $source, $extId, $issue, $apiKeyId) {
                    $customerId = self::resolveCustomer($tenantId, is_array($in['customer'] ?? null) ? $in['customer'] : [], $source);
                    $id = InvoiceService::createDraft($tenantId, self::invoiceInput($tenantId, $customerId, $in));
                    Db::update('bookkeeping_invoices', ['external_source' => $source, 'external_id' => $extId, 'api_key_id' => $apiKeyId], ['id' => $id, 'tenant_id' => $tenantId]);
                    self::checkExpectedTotal($tenantId, $id, $in);
                    if ($issue) {
                        InvoiceService::issue($tenantId, $id);
                    }
                    Audit::log($tenantId, 'invoice', $id, 'api_created', null, ['source' => $source, 'external_id' => $extId]);
                    return $id;
                });
                if ($issue) {
                    try {
                        InvoiceService::attachPdf($tenantId, $id);
                    } catch (\Throwable $e) {
                        error_log('[bookkeeping] invoice PDF attach failed: ' . $e->getMessage());
                    }
                }
            }
            // Also on a retry, so an invoice whose e-mail failed the first time is sent the next time.
            $emailError = $send ? self::sendOnce($tenantId, $id) : null;
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        return ['invoice' => InvoiceService::find($tenantId, $id), 'replay' => $replay, 'email_error' => $emailError];
    }

    public static function source(array $in): string
    {
        return mb_substr(trim(self::str($in['source'] ?? 'api')), 0, 50) ?: 'api';
    }

    public static function findId(int $tenantId, string $source, string $extId): ?int
    {
        $id = Db::value('SELECT id FROM bookkeeping_invoices WHERE tenant_id = ? AND external_source = ? AND external_id = ?', [$tenantId, $source, $extId]);
        return $id ? (int) $id : null;
    }

    /**
     * The bookkeeping customer for a call:
     *  1. the customer already linked to the external system's own id: its details are updated with what was sent;
     *  2. otherwise a customer with the same organisation number: linked, and only empty details are filled in;
     *  3. otherwise a new customer is created.
     */
    public static function resolveCustomer(int $tenantId, array $in, string $source): int
    {
        $fields = [];
        foreach (['name', 'org_nr', 'vat_number', 'email', 'phone', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'vat_type', 'language', 'payment_terms', 'their_reference'] as $k) {
            $v = trim(self::str($in[$k] ?? ''));
            if ($v !== '') {
                $fields[$k] = $v;
            }
        }
        $extId = mb_substr(trim(self::str($in['external_id'] ?? '')), 0, 100);
        $org = self::orgDigits($fields['org_nr'] ?? '');
        if ($extId === '' && $org === '') {
            // Without either there is nothing to recognise the customer by, and every invoice would create a new one.
            throw new ValidationException('api.inv_customer_id');
        }
        if ($extId !== '') {
            $c = Db::one('SELECT * FROM bookkeeping_customers WHERE tenant_id = ? AND external_source = ? AND external_id = ?', [$tenantId, $source, $extId]);
            if ($c) {
                return self::updateCustomer($tenantId, $c, $fields);
            }
        }
        if ($org !== '') {
            foreach (Db::all("SELECT * FROM bookkeeping_customers WHERE tenant_id = ? AND org_nr <> '' ORDER BY is_active DESC, id", [$tenantId]) as $c) {
                if (self::orgDigits($c['org_nr']) !== $org) {
                    continue;
                }
                if ($extId !== '' && $c['external_id'] === null) {
                    Db::update('bookkeeping_customers', ['external_source' => $source, 'external_id' => $extId], ['id' => $c['id'], 'tenant_id' => $tenantId]);
                }
                return self::updateCustomer($tenantId, $c, array_filter($fields, fn ($k) => (string) ($c[$k] ?? '') === '', ARRAY_FILTER_USE_KEY));
            }
        }
        $fields['payment_terms'] ??= (string) InvoiceService::settings($tenantId)['payment_terms'];
        $id = CustomerService::save($tenantId, $fields);
        if ($extId !== '') {
            Db::update('bookkeeping_customers', ['external_source' => $source, 'external_id' => $extId], ['id' => $id, 'tenant_id' => $tenantId]);
        }
        return $id;
    }

    private static function updateCustomer(int $tenantId, array $c, array $fields): int
    {
        $changed = array_filter($fields, fn ($v, $k) => (string) $c[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            CustomerService::save($tenantId, $changed + $c);
        }
        return (int) $c['id'];
    }

    private static function orgDigits(string $s): string
    {
        $d = preg_replace('/\D/', '', $s) ?? '';
        return strlen($d) === 12 ? substr($d, 2) : $d;
    }

    /** The call's invoice as InvoiceService input. Prices may be given incl. VAT (price_incl_vat). */
    private static function invoiceInput(int $tenantId, int $customerId, array $in): array
    {
        $domestic = CustomerService::find($tenantId, $customerId)['vat_type'] === 'se';
        $vatRegistered = (bool) Db::value('SELECT vat_registered FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $rows = [];
        foreach (is_array($in['rows'] ?? null) ? array_values($in['rows']) : [] as $i => $r) {
            $r = is_array($r) ? $r : [];
            $rate = (int) self::str($r['vat_rate'] ?? 25);
            $price = Money::parse(self::str($r['price'] ?? ''));
            $gross = Money::parse(self::str($r['price_incl_vat'] ?? ''));
            if ($gross !== null) {
                // The VAT that will really be charged: none abroad, or when the company is not VAT registered.
                $price = (int) round($gross / (1 + ($domestic && $vatRegistered ? $rate : 0) / 100));
            }
            if ($price === null) {
                throw new ValidationException('api.inv_price', ['row' => $i + 1]);
            }
            $account = trim(self::str($r['account'] ?? ''));
            if ($account !== '' && (!preg_match('/^3\d{3}$/', $account) || !Db::value('SELECT 1 FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tenantId, (int) $account]))) {
                throw new ValidationException('error.unknown_account', ['account' => $account, 'row' => $i + 1]);
            }
            $rows[] = [
                'description' => self::str($r['description'] ?? ''),
                'quantity' => self::str($r['quantity'] ?? '1'),
                'unit' => self::str($r['unit'] ?? ''),
                'price' => Money::toDecimal($price),
                'vat_rate' => $rate,
                'account' => $account,
            ];
        }
        $out = ['customer_id' => $customerId, 'rows' => $rows];
        foreach (['invoice_date', 'due_date', 'delivery_date', 'payment_terms', 'our_reference', 'their_reference', 'notes'] as $k) {
            if (isset($in[$k]) && self::str($in[$k]) !== '') {
                $out[$k] = self::str($in[$k]);
            }
        }
        return $out;
    }

    /** "expected_total": refuse the invoice when it would not be for the amount the external system agreed with the customer. */
    private static function checkExpectedTotal(int $tenantId, int $id, array $in): void
    {
        $expected = Money::parse(self::str($in['expected_total'] ?? ''));
        $total = (int) Db::value('SELECT total_ore FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
        if ($expected !== null && $expected !== $total) {
            throw new ValidationException('api.inv_total', ['expected' => Money::toDecimal($expected), 'total' => Money::toDecimal($total)]);
        }
    }

    /** E-mail an issued invoice that has not been sent yet. Returns why it could not be sent, or null. The invoice stands either way. */
    private static function sendOnce(int $tenantId, int $id): ?string
    {
        $inv = InvoiceService::find($tenantId, $id);
        if ($inv['status'] === 'draft' || $inv['sent_at']) {
            return null;
        }
        $mail = InvoiceService::emailDraft($tenantId, $inv);
        try {
            InvoiceService::email($tenantId, $id, $mail['to'], $mail['subject'], $mail['body'], $mail['attach_pdf']);
            return null;
        } catch (ValidationException $e) {
            return $e->translated();
        } catch (\Throwable $e) {
            error_log('[bookkeeping] API invoice mail failed: ' . $e->getMessage());
            return 'The e-mail could not be sent';
        }
    }

    /** The invoice as JSON for the external system. Status: draft | issued | paid | credited. */
    public static function out(array $inv): array
    {
        // Offsets against a credit invoice have no voucher: no money was received.
        $credited = $paid = 0;
        $paidDate = null;
        foreach ($inv['payments'] as $p) {
            if ($p['voucher_id'] === null) {
                $credited += (int) $p['amount_ore'];
            } else {
                $paid += (int) $p['amount_ore'];
                $paidDate = $p['pay_date'];
            }
        }
        $c = $inv['customer_id'] ? CustomerService::find((int) $inv['tenant_id'], (int) $inv['customer_id']) : null;
        $kr = fn (int|string $ore) => Money::toDecimal((int) $ore);
        return [
            'id' => (int) $inv['id'],
            'source' => $inv['external_source'] ?? null,
            'external_id' => $inv['external_id'] ?? null,
            'kind' => $inv['kind'],
            'number' => $inv['number'] === null ? null : (int) $inv['number'],
            'status' => $inv['status'] === 'paid' && $paid === 0 ? 'credited' : $inv['status'],
            'invoice_date' => $inv['invoice_date'],
            'due_date' => $inv['due_date'],
            'ocr' => $inv['ocr'],
            'currency' => $inv['currency'],
            'net' => $kr($inv['net_ore']),
            'vat' => $kr($inv['vat_ore']),
            'total' => $kr($inv['total_ore']),
            'paid' => $kr($paid),
            'credited' => $kr($credited),
            'remaining' => $kr(InvoiceService::remaining($inv)),
            'paid_date' => $inv['status'] === 'paid' ? $paidDate : null,
            'sent_at' => $inv['sent_at'] ? str_replace(' ', 'T', $inv['sent_at']) . 'Z' : null,
            'customer' => $c ? ['id' => (int) $c['id'], 'customer_no' => (int) $c['customer_no'], 'external_id' => $c['external_id'] ?? null, 'name' => $c['name']] : null,
            'public_url' => $inv['public_token'] ? InvoiceService::publicUrl($inv) : null,
        ];
    }

    /** JSON scalars as strings; anything else (arrays, objects) is treated as missing. */
    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
