<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;

/**
 * Customer invoices (kundfakturor) and their automatic bookkeeping.
 *
 * Lifecycle: draft (autosaved, editable) -> issued (gapless number, locked; corrections via a credit invoice)
 * -> paid (when payments and credit offsets cover the total).
 *
 * Bookkeeping follows the company's accounting method:
 *  - faktureringsmetoden (invoice): on issue  D 1510 / C 30xx (net per account) / C 26x1 (VAT per rate) / ±3740 (rounding);
 *                                   on payment D 1930 / C 1510.
 *  - kontantmetoden (cash):         nothing on issue; on payment D 1930 / C 30xx + 26x1 + 3740 in proportion to the amount paid.
 * Credit invoices are negative invoices; they are booked the same way with the signs reversed.
 */
final class InvoiceService
{
    public const MAX_ROWS = 200;
    public const RECEIVABLES = 1510;
    public const ROUNDING = 3740;

    // ---------------------------------------------------------------- settings

    public static function settings(int $tenantId): array
    {
        $s = Db::one('SELECT * FROM bookkeeping_invoice_settings WHERE tenant_id = ?', [$tenantId]);
        if (!$s) {
            Db::run('INSERT IGNORE INTO bookkeeping_invoice_settings (tenant_id) VALUES (?)', [$tenantId]);
            $s = Db::one('SELECT * FROM bookkeeping_invoice_settings WHERE tenant_id = ?', [$tenantId]);
        }
        return $s;
    }

    /** Series for payment vouchers (C by default; A for a company without that series). */
    public static function paymentSeries(int $tenantId, ?array $settings = null): string
    {
        $settings ??= self::settings($tenantId);
        return VoucherSeries::pick($tenantId, (string) ($settings['payment_series'] ?? VoucherSeries::CUSTOMER_PAYMENT));
    }

    public static function saveSettings(int $tenantId, array $in): void
    {
        $before = self::settings($tenantId);
        $series = strtoupper(trim((string) ($in['voucher_series'] ?? VoucherSeries::CUSTOMER_INVOICE))) ?: VoucherSeries::CUSTOMER_INVOICE;
        $paySeries = strtoupper(trim((string) ($in['payment_series'] ?? VoucherSeries::CUSTOMER_PAYMENT))) ?: VoucherSeries::CUSTOMER_PAYMENT;
        foreach ([$series, $paySeries] as $code) {
            if (!Db::value('SELECT 1 FROM bookkeeping_voucher_series WHERE tenant_id = ? AND code = ?', [$tenantId, $code])) {
                throw new ValidationException('error.invalid_series');
            }
        }
        $bank = (int) ($in['bank_account'] ?? 1930);
        if (!Db::value('SELECT 1 FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tenantId, $bank])) {
            throw new ValidationException('error.unknown_account', ['account' => $bank, 'row' => 1]);
        }
        $data = [
            'next_number' => max(1, (int) ($in['next_number'] ?? 1)),
            'payment_terms' => max(0, min(365, (int) ($in['payment_terms'] ?? 30))),
            'round_to_krona' => !empty($in['round_to_krona']) ? 1 : 0,
            'voucher_series' => $series,
            'payment_series' => $paySeries,
            'bank_account' => $bank,
            'our_reference' => mb_substr(trim((string) ($in['our_reference'] ?? '')), 0, 191),
            'late_interest' => mb_substr(trim((string) ($in['late_interest'] ?? '')), 0, 191),
            'footer_text' => mb_substr(trim((string) ($in['footer_text'] ?? '')), 0, 1000),
            'email_subject' => mb_substr(trim((string) ($in['email_subject'] ?? '')), 0, 255),
            'email_body' => mb_substr(trim((string) ($in['email_body'] ?? '')), 0, 5000),
            'email_bcc_self' => !empty($in['email_bcc_self']) ? 1 : 0,
        ];
        Db::update('bookkeeping_invoice_settings', $data, ['tenant_id' => $tenantId]);
        Audit::log($tenantId, 'invoice_settings', $tenantId, 'updated', $before, $data);
    }

    // ---------------------------------------------------------------- reading

    public static function find(int $tenantId, int $id): ?array
    {
        $inv = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
        if ($inv) {
            $inv['rows'] = Db::all('SELECT * FROM bookkeeping_invoice_rows WHERE invoice_id = ? ORDER BY row_no', [$id]);
            $inv['payments'] = Db::all('SELECT * FROM bookkeeping_invoice_payments WHERE invoice_id = ? ORDER BY pay_date, id', [$id]);
        }
        return $inv;
    }

    public static function list(int $tenantId, array $filter = []): array
    {
        $sql = "SELECT i.*,
                  (SELECT MIN(e.created_at) FROM bookkeeping_invoice_events e WHERE e.invoice_id = i.id AND e.event IN ('viewed','downloaded')) AS viewed_at,
                  (SELECT MIN(e.created_at) FROM bookkeeping_invoice_events e WHERE e.invoice_id = i.id AND e.event = 'email_opened') AS opened_at
                FROM bookkeeping_invoices i WHERE i.tenant_id = ?";
        $p = [$tenantId];
        switch ($filter['status'] ?? '') {
            case 'draft': $sql .= " AND i.status = 'draft'"; break;
            case 'unpaid': $sql .= " AND i.status = 'issued'"; break;
            case 'overdue': $sql .= " AND i.status = 'issued' AND i.due_date < ?"; $p[] = date('Y-m-d'); break;
            case 'paid': $sql .= " AND i.status = 'paid'"; break;
        }
        if (!empty($filter['customer_id'])) {
            $sql .= ' AND i.customer_id = ?';
            $p[] = (int) $filter['customer_id'];
        }
        if (($q = trim((string) ($filter['q'] ?? ''))) !== '') {
            $sql .= ' AND (i.customer_name LIKE ? OR i.number = ? OR i.ocr = ?)';
            array_push($p, '%' . $q . '%', ctype_digit($q) ? (int) $q : -1, $q);
        }
        $sql .= " ORDER BY i.status = 'draft' DESC, i.number DESC, i.id DESC";
        return Db::all($sql, $p);
    }

    /** Sums for the list header: unpaid, overdue. */
    public static function summary(int $tenantId): array
    {
        $r = Db::one(
            "SELECT COALESCE(SUM(total_ore - paid_ore), 0) AS unpaid, COALESCE(SUM(CASE WHEN due_date < ? THEN total_ore - paid_ore ELSE 0 END), 0) AS overdue,
                    COUNT(*) AS n_unpaid, COALESCE(SUM(due_date < ?), 0) AS n_overdue
             FROM bookkeeping_invoices WHERE tenant_id = ? AND status = 'issued'",
            [date('Y-m-d'), date('Y-m-d'), $tenantId]
        );
        return array_map('intval', $r);
    }

    public static function isOverdue(array $inv): bool
    {
        return $inv['status'] === 'issued' && $inv['due_date'] < date('Y-m-d');
    }

    public static function remaining(array $inv): int
    {
        return (int) $inv['total_ore'] - (int) $inv['paid_ore'];
    }

    // ---------------------------------------------------------------- calculation

    /** Sales account for a row given the customer's VAT type. */
    public static function salesAccount(string $vatType, int $rate, string $kind, ?int $productAccount): int
    {
        return match ($vatType) {
            'eu' => $kind === 'goods' ? 3108 : 3308,
            'export' => $kind === 'goods' ? 3105 : 3305,
            default => $productAccount ?? ProductService::defaultAccount($rate),
        };
    }

    /**
     * The sales account of a saved row when it was chosen for that row (through the API) rather than given by the
     * product, the VAT rate or the customer's country. It has to follow the row when the invoice is edited or credited.
     */
    public static function customAccount(array $row): string
    {
        $acc = (int) $row['account_number'];
        return $row['product_id'] || !$acc || in_array($acc, [3001, 3002, 3003, 3004, 3105, 3108, 3305, 3308], true) ? '' : (string) $acc;
    }

    /** Quantity for display: 1250 -> "12,5", 200 -> "2". */
    public static function formatQty(int $centi): string
    {
        $s = Money::format($centi);
        if (preg_match('/^(.*[,.]\d*?)0+$/', $s, $m)) {
            $s = $m[1];
        }
        return rtrim($s, ',.');
    }

    /** Net amount of a row: quantity (hundredths) × unit price, rounded to öre (half away from zero). */
    public static function rowNet(int $quantityCenti, int $unitPriceOre): int
    {
        return (int) round($quantityCenti * $unitPriceOre / 100);
    }

    /**
     * Totals for normalized rows.
     * @return array{net:int, vat:int, rounding:int, total:int, by_rate:array<int,array{net:int,vat:int}>}
     */
    public static function totals(array $rows, bool $roundToKrona): array
    {
        $byRate = [];
        $net = 0;
        foreach ($rows as $r) {
            $rate = (int) $r['vat_rate'];
            $byRate[$rate] ??= ['net' => 0, 'vat' => 0];
            $byRate[$rate]['net'] += (int) $r['net_ore'];
            $net += (int) $r['net_ore'];
        }
        krsort($byRate);
        $vat = 0;
        foreach ($byRate as $rate => &$g) {
            $g['vat'] = (int) round($g['net'] * $rate / 100);
            $vat += $g['vat'];
        }
        unset($g);
        $gross = $net + $vat;
        $total = $roundToKrona ? (int) (round($gross / 100) * 100) : $gross;
        return ['net' => $net, 'vat' => $vat, 'rounding' => $total - $gross, 'total' => $total, 'by_rate' => $byRate];
    }

    /** Validate and compute an invoice from client input (draft rules: lenient, nothing required). */
    public static function normalize(int $tenantId, array $in): array
    {
        $date = self::validDate((string) ($in['invoice_date'] ?? ''), 'error.invalid_date');
        $customer = null;
        if (!empty($in['customer_id'])) {
            $customer = CustomerService::find($tenantId, (int) $in['customer_id']);
            if (!$customer) {
                throw new ValidationException('inv.error_customer');
            }
        }
        $settings = self::settings($tenantId);
        $terms = isset($in['payment_terms']) && $in['payment_terms'] !== '' ? max(0, min(365, (int) $in['payment_terms'])) : (int) ($customer['payment_terms'] ?? $settings['payment_terms']);
        $due = !empty($in['due_date']) ? self::validDate((string) $in['due_date'], 'error.invalid_date') : (new \DateTimeImmutable($date))->modify("+$terms days")->format('Y-m-d');
        if ($due < $date) {
            throw new ValidationException('inv.error_due_before_date');
        }
        $delivery = !empty($in['delivery_date']) ? self::validDate((string) $in['delivery_date'], 'error.invalid_date') : null;
        $vatType = $customer['vat_type'] ?? 'se';
        $vatRegistered = (bool) Db::value('SELECT vat_registered FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $products = [];
        foreach (ProductService::all($tenantId) as $p) {
            $products[(int) $p['id']] = $p;
        }
        $rows = [];
        $hasAccount = fn (int $n) => (bool) Db::value('SELECT 1 FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tenantId, $n]);
        foreach (array_values((array) ($in['rows'] ?? [])) as $r) {
            $pid = (int) ($r['product_id'] ?? 0);
            $product = $products[$pid] ?? null;
            $text = mb_substr(trim((string) ($r['description'] ?? '')), 0, 500);
            $qty = Money::parse($r['quantity'] ?? null);
            $price = Money::parse($r['price'] ?? null);
            if (!$product && $text === '' && !$price) {
                continue;
            }
            $rate = (int) ($r['vat_rate'] ?? ($product['vat_rate'] ?? 25));
            if (!in_array($rate, ProductService::VAT_RATES, true)) {
                throw new ValidationException('inv.error_vat_rate');
            }
            if ($vatType !== 'se' || !$vatRegistered) {
                $rate = 0;
            }
            $account = $product ? $product['account_number'] : ((int) ($r['account'] ?? 0) ?: null);
            if (!$product && $account !== null && !$hasAccount($account)) {
                $account = null;
            }
            $qty ??= 100;
            $price ??= 0;
            $rows[] = [
                'product_id' => $product ? $pid : null,
                'description' => $text,
                'quantity_centi' => $qty,
                'unit' => mb_substr(trim((string) ($r['unit'] ?? ($product['unit'] ?? ''))), 0, 20),
                'unit_price_ore' => $price,
                'vat_rate' => $rate,
                'account_number' => self::salesAccount($vatType, $rate, $product['kind'] ?? 'service', $account !== null ? (int) $account : null),
                'net_ore' => self::rowNet($qty, $price),
            ];
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ValidationException('error.too_many_rows');
        }
        $totals = self::totals($rows, (bool) $settings['round_to_krona']);
        return [
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'invoice_date' => $date,
            'due_date' => $due,
            'delivery_date' => $delivery,
            'payment_terms' => $terms,
            'vat_type' => $vatType,
            'language' => $customer['language'] ?? 'sv',
            'our_reference' => mb_substr(trim((string) ($in['our_reference'] ?? '')), 0, 191),
            'their_reference' => mb_substr(trim((string) ($in['their_reference'] ?? ($customer['their_reference'] ?? ''))), 0, 191),
            'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 2000),
            'net_ore' => $totals['net'],
            'vat_ore' => $totals['vat'],
            'rounding_ore' => $totals['rounding'],
            'total_ore' => $totals['total'],
            'rows' => $rows,
        ];
    }

    private static function validDate(string $s, string $err): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if (!$d || $d->format('Y-m-d') !== $s) {
            throw new ValidationException($err);
        }
        return $s;
    }

    // ---------------------------------------------------------------- drafts

    public static function createDraft(int $tenantId, array $in, string $kind = 'invoice', ?int $creditOf = null): int
    {
        $in['invoice_date'] ??= date('Y-m-d');
        if (!isset($in['our_reference'])) {
            $in['our_reference'] = self::settings($tenantId)['our_reference'] ?: (string) (Auth::user()['name'] ?? '');
        }
        $data = self::normalize($tenantId, $in);
        return Db::transaction(function () use ($tenantId, $data, $kind, $creditOf) {
            $rows = $data['rows'];
            unset($data['rows']);
            $id = Db::insert('bookkeeping_invoices', $data + ['tenant_id' => $tenantId, 'kind' => $kind, 'credit_of_invoice_id' => $creditOf, 'created_by' => Auth::id()]);
            self::writeRows($tenantId, $id, $rows);
            return $id;
        });
    }

    /** Autosave of a draft. @return array{revision:int, totals:array, errors:array} */
    public static function saveDraft(int $tenantId, int $id, array $in, ?int $expectedRevision = null): array
    {
        return Db::transaction(function () use ($tenantId, $id, $in, $expectedRevision) {
            $inv = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$inv) {
                throw new HttpException(404);
            }
            if ($inv['status'] !== 'draft') {
                throw new ValidationException('inv.error_not_draft');
            }
            if ($expectedRevision !== null && $expectedRevision !== (int) $inv['revision']) {
                throw new ValidationException('error.revision_conflict');
            }
            $data = self::normalize($tenantId, $in);
            $rows = $data['rows'];
            unset($data['rows']);
            Db::update('bookkeeping_invoices', $data + ['revision' => (int) $inv['revision'] + 1], ['id' => $id, 'tenant_id' => $tenantId]);
            self::writeRows($tenantId, $id, $rows);
            return [
                'revision' => (int) $inv['revision'] + 1,
                'totals' => ['net' => $data['net_ore'], 'vat' => $data['vat_ore'], 'rounding' => $data['rounding_ore'], 'total' => $data['total_ore']],
                'errors' => self::issueErrors($data + ['rows' => $rows, 'kind' => $inv['kind']]),
            ];
        });
    }

    public static function deleteDraft(int $tenantId, int $id): void
    {
        $inv = self::find($tenantId, $id);
        if (!$inv) {
            throw new HttpException(404);
        }
        if ($inv['status'] !== 'draft') {
            throw new ValidationException('inv.error_not_draft');
        }
        Db::run('DELETE FROM bookkeeping_invoices WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    private static function writeRows(int $tenantId, int $invoiceId, array $rows): void
    {
        Db::run('DELETE FROM bookkeeping_invoice_rows WHERE invoice_id = ?', [$invoiceId]);
        foreach ($rows as $i => $r) {
            Db::insert('bookkeeping_invoice_rows', $r + ['invoice_id' => $invoiceId, 'tenant_id' => $tenantId, 'row_no' => $i + 1]);
        }
    }

    /** Errors that prevent issuing (translation keys). */
    public static function issueErrors(array $inv): array
    {
        $e = [];
        if (empty($inv['customer_id'])) {
            $e[] = 'inv.error_customer_required';
        }
        $rows = array_filter($inv['rows'], fn ($r) => (int) $r['net_ore'] !== 0);
        if (!$rows) {
            $e[] = 'inv.error_no_rows';
        }
        foreach ($inv['rows'] as $r) {
            if (trim((string) $r['description']) === '') {
                $e[] = 'inv.error_row_text';
                break;
            }
        }
        $total = (int) $inv['total_ore'];
        if ($inv['kind'] === 'invoice' && $total <= 0) {
            $e[] = 'inv.error_total_positive';
        }
        if ($inv['kind'] === 'credit' && $total >= 0) {
            $e[] = 'inv.error_credit_negative';
        }
        return array_values(array_unique($e));
    }

    // ---------------------------------------------------------------- issue

    /** Luhn (mod 10) check digit, as used for bankgiro OCR references. */
    public static function luhn(string $digits): int
    {
        $sum = 0;
        $alt = true;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($alt) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $alt = !$alt;
        }
        return (10 - $sum % 10) % 10;
    }

    public static function ocr(int $number): string
    {
        return $number . self::luhn((string) $number);
    }

    public static function usesCashMethod(int $tenantId): bool
    {
        return Db::value('SELECT accounting_method FROM bookkeeping_tenants WHERE id = ?', [$tenantId]) === 'cash';
    }

    /**
     * Issue a draft: assign the next invoice number, freeze the customer details and book it
     * (faktureringsmetoden). A credit invoice is offset against the invoice it credits.
     */
    public static function issue(int $tenantId, int $id): array
    {
        return Db::transaction(function () use ($tenantId, $id) {
            $inv = self::find($tenantId, $id);
            if (!$inv) {
                throw new HttpException(404);
            }
            if ($inv['status'] !== 'draft') {
                throw new ValidationException('inv.error_not_draft');
            }
            // Recalculate from current products/customer so what is issued is what was shown.
            $errors = self::issueErrors($inv);
            if ($errors) {
                throw new ValidationException($errors[0]);
            }
            $customer = CustomerService::find($tenantId, (int) $inv['customer_id']);
            if (!$customer) {
                throw new ValidationException('inv.error_customer');
            }
            $settings = Db::one('SELECT * FROM bookkeeping_invoice_settings WHERE tenant_id = ? FOR UPDATE', [$tenantId]) ?? self::settings($tenantId);
            $number = max((int) $settings['next_number'], (int) Db::value('SELECT COALESCE(MAX(number), 0) + 1 FROM bookkeeping_invoices WHERE tenant_id = ?', [$tenantId]));
            $update = [
                'number' => $number,
                'status' => 'issued',
                'ocr' => self::ocr($number),
                'public_token' => bin2hex(random_bytes(16)),
                'customer_name' => $customer['name'],
                'customer_address' => CustomerService::address($customer),
                'customer_org_nr' => $customer['org_nr'],
                'customer_vat_number' => $customer['vat_number'],
                'customer_email' => $customer['email'],
                'language' => $customer['language'],
                'issued_by' => Auth::id(),
                'issued_at' => gmdate('Y-m-d H:i:s'),
                'revision' => (int) $inv['revision'] + 1,
            ];
            Db::update('bookkeeping_invoices', $update, ['id' => $id, 'tenant_id' => $tenantId]);
            Db::update('bookkeeping_invoice_settings', ['next_number' => $number + 1], ['tenant_id' => $tenantId]);
            $inv = array_merge($inv, $update);

            if (!self::usesCashMethod($tenantId)) {
                $voucherId = VoucherService::createPosted($tenantId, [
                    'date' => $inv['invoice_date'],
                    'series' => $settings['voucher_series'],
                    'description' => self::voucherText($inv),
                    'rows' => self::issueRows($inv),
                ], 'invoice');
                Db::update('bookkeeping_invoices', ['voucher_id' => $voucherId], ['id' => $id]);
            }
            Audit::log($tenantId, 'invoice', $id, 'issued', null, ['number' => $number, 'total_ore' => (int) $inv['total_ore'], 'customer' => $customer['name']]);

            if ($inv['kind'] === 'credit' && $inv['credit_of_invoice_id']) {
                self::offsetCredit($tenantId, $id, (int) $inv['credit_of_invoice_id'], $inv['invoice_date']);
            }
            return self::find($tenantId, $id);
        });
    }

    public static function voucherText(array $inv, string $prefix = ''): string
    {
        $what = $inv['kind'] === 'credit' ? 'Kreditfaktura' : 'Kundfaktura';
        return mb_substr(trim($prefix . ' ' . ($prefix ? mb_strtolower($what) : $what)) . ' ' . $inv['number'] . ', ' . $inv['customer_name'], 0, 255);
    }

    /** Signed credit-side lines of an invoice: [account => öre] for sales, VAT and rounding (sum = total). */
    public static function creditLines(array $inv): array
    {
        $lines = [];
        foreach ($inv['rows'] as $r) {
            $lines[(int) $r['account_number']] = ($lines[(int) $r['account_number']] ?? 0) + (int) $r['net_ore'];
        }
        $byRate = self::totals($inv['rows'], false)['by_rate'];
        foreach ($byRate as $rate => $g) {
            if ($rate > 0 && $g['vat'] !== 0) {
                $acc = AccountService::vatAccountFor(3000, $rate);
                $lines[$acc] = ($lines[$acc] ?? 0) + $g['vat'];
            }
        }
        if ((int) $inv['rounding_ore'] !== 0) {
            $lines[self::ROUNDING] = ($lines[self::ROUNDING] ?? 0) + (int) $inv['rounding_ore'];
        }
        // Totals were computed at save time; keep the voucher balanced even if VAT was rounded differently.
        $diff = (int) $inv['total_ore'] - array_sum($lines);
        if ($diff !== 0) {
            $lines[self::ROUNDING] = ($lines[self::ROUNDING] ?? 0) + $diff;
        }
        return array_filter($lines, fn ($v) => $v !== 0);
    }

    /** Voucher input rows for issuing (faktureringsmetoden). Negative amounts flip side automatically. */
    public static function issueRows(array $inv): array
    {
        $rows = [['account' => (string) self::RECEIVABLES, 'debit' => Money::toDecimal((int) $inv['total_ore']), 'credit' => '']];
        foreach (self::creditLines($inv) as $acc => $amt) {
            $rows[] = ['account' => (string) $acc, 'debit' => '', 'credit' => Money::toDecimal($amt)];
        }
        return $rows;
    }

    // ---------------------------------------------------------------- payments

    /**
     * Register a payment (or, for a credit invoice, a refund as a negative amount).
     * Books D bank / C 1510 (invoice method) or D bank / C sales + VAT pro rata (cash method).
     */
    public static function registerPayment(int $tenantId, int $id, string $date, int $amountOre, ?int $bankAccount = null, string $note = ''): int
    {
        self::validDate($date, 'error.invalid_date');
        return Db::transaction(function () use ($tenantId, $id, $date, $amountOre, $bankAccount, $note) {
            $inv = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$inv) {
                throw new HttpException(404);
            }
            if ($inv['status'] !== 'issued') {
                throw new ValidationException($inv['status'] === 'paid' ? 'inv.error_already_paid' : 'inv.error_not_issued');
            }
            $remaining = self::remaining($inv);
            if ($amountOre === 0 || ($amountOre > 0) !== ($remaining > 0) || abs($amountOre) > abs($remaining)) {
                throw new ValidationException('inv.error_payment_amount', ['max' => Money::format(abs($remaining))]);
            }
            $settings = self::settings($tenantId);
            $bank = $bankAccount ?: (int) $settings['bank_account'];
            $inv = self::find($tenantId, $id);
            $rows = [['account' => (string) $bank, 'debit' => Money::toDecimal($amountOre), 'credit' => '']];
            if (self::usesCashMethod($tenantId)) {
                foreach (self::cashAllocation($inv, (int) $inv['paid_ore'], $amountOre) as $acc => $amt) {
                    $rows[] = ['account' => (string) $acc, 'debit' => '', 'credit' => Money::toDecimal($amt)];
                }
            } else {
                $rows[] = ['account' => (string) self::RECEIVABLES, 'debit' => '', 'credit' => Money::toDecimal($amountOre)];
            }
            $voucherId = VoucherService::createPosted($tenantId, [
                'date' => $date,
                'series' => self::paymentSeries($tenantId, $settings),
                'description' => self::voucherText($inv, $amountOre < 0 ? 'Återbetalning' : 'Inbetalning'),
                'rows' => $rows,
            ], 'invoice_payment');
            $pid = Db::insert('bookkeeping_invoice_payments', [
                'invoice_id' => $id, 'tenant_id' => $tenantId, 'pay_date' => $date, 'amount_ore' => $amountOre,
                'account_number' => $bank, 'voucher_id' => $voucherId, 'note' => mb_substr($note, 0, 255), 'created_by' => Auth::id(),
            ]);
            self::applyPaid($tenantId, $id, $amountOre);
            Audit::log($tenantId, 'invoice', $id, 'payment', null, ['date' => $date, 'amount_ore' => $amountOre, 'voucher_id' => $voucherId]);
            return $pid;
        });
    }

    /**
     * Kontantmetoden: the part of each credit line that a payment covers. Cumulative rounding, so the
     * sum of all payments books exactly the invoice's lines once it is fully paid.
     */
    public static function cashAllocation(array $inv, int $paidBefore, int $amount): array
    {
        $total = (int) $inv['total_ore'];
        $after = $paidBefore + $amount;
        $out = [];
        foreach (self::creditLines($inv) as $acc => $line) {
            $out[$acc] = (int) round($line * $after / $total) - (int) round($line * $paidBefore / $total);
        }
        $diff = $amount - array_sum($out);
        if ($diff !== 0 && $out) {
            uasort($out, fn ($a, $b) => abs($b) <=> abs($a));
            $big = array_key_first($out);
            $out[$big] += $diff;
        }
        return array_filter($out, fn ($v) => $v !== 0);
    }

    /**
     * Record that an already booked verifikat pays (part of) an invoice, without booking anything new.
     * Used when a payment was booked on 1510 by hand and is linked to the invoice afterwards. Returns the payment id.
     */
    public static function attachPayment(int $tenantId, int $id, string $date, int $amountOre, int $voucherId, ?int $account, string $note = ''): int
    {
        return Db::transaction(function () use ($tenantId, $id, $date, $amountOre, $voucherId, $account, $note) {
            $inv = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$inv) {
                throw new HttpException(404);
            }
            if ($inv['status'] !== 'issued') {
                throw new ValidationException($inv['status'] === 'paid' ? 'inv.error_already_paid' : 'inv.error_not_issued');
            }
            $remaining = self::remaining($inv);
            if ($amountOre <= 0 || $amountOre > $remaining) {
                throw new ValidationException('inv.error_payment_amount', ['max' => Money::format($remaining)]);
            }
            $pid = Db::insert('bookkeeping_invoice_payments', [
                'invoice_id' => $id, 'tenant_id' => $tenantId, 'pay_date' => $date, 'amount_ore' => $amountOre,
                'account_number' => $account, 'voucher_id' => $voucherId, 'note' => mb_substr($note, 0, 255), 'created_by' => Auth::id(),
            ]);
            self::applyPaid($tenantId, $id, $amountOre);
            Audit::log($tenantId, 'invoice', $id, 'payment', null, ['date' => $date, 'amount_ore' => $amountOre, 'voucher_id' => $voucherId, 'linked' => true]);
            return $pid;
        });
    }

    /** Remove a payment record (the verifikat is handled by the caller); the invoice is open again. */
    public static function detachPayment(int $tenantId, int $paymentId): void
    {
        Db::transaction(function () use ($tenantId, $paymentId) {
            $p = Db::one('SELECT * FROM bookkeeping_invoice_payments WHERE tenant_id = ? AND id = ?', [$tenantId, $paymentId]);
            if (!$p) {
                return;
            }
            Db::run('DELETE FROM bookkeeping_invoice_payments WHERE id = ?', [$paymentId]);
            $wasPaid = Db::value('SELECT status FROM bookkeeping_invoices WHERE id = ?', [$p['invoice_id']]) === 'paid';
            Db::run("UPDATE bookkeeping_invoices SET paid_ore = paid_ore - ?, status = IF(status = 'paid', 'issued', status) WHERE id = ? AND tenant_id = ?", [(int) $p['amount_ore'], $p['invoice_id'], $tenantId]);
            Audit::log($tenantId, 'invoice', (int) $p['invoice_id'], 'payment_removed', $p, null);
            if ($wasPaid) {
                WebhookService::queue($tenantId, self::find($tenantId, (int) $p['invoice_id']), 'invoice.reopened');
            }
        });
    }

    private static function applyPaid(int $tenantId, int $id, int $amountOre): void
    {
        Db::run('UPDATE bookkeeping_invoices SET paid_ore = paid_ore + ?, status = IF(paid_ore = total_ore, \'paid\', status) WHERE id = ? AND tenant_id = ?', [$amountOre, $id, $tenantId]);
        // MariaDB evaluates SET left to right, so status sees the new paid_ore.
        $inv = self::find($tenantId, $id);
        if ($inv['status'] === 'paid') {
            WebhookService::queue($tenantId, $inv, 'invoice.' . InvoiceApiService::out($inv)['status']);
        }
    }

    /** Offset an issued credit invoice against the invoice it credits (no money moves, no voucher). */
    private static function offsetCredit(int $tenantId, int $creditId, int $originalId, string $date): void
    {
        $orig = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $originalId]);
        $credit = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, $creditId]);
        if (!$orig || $orig['status'] !== 'issued') {
            return; // already paid: the customer gets a refund, registered on the credit invoice
        }
        $amount = min(self::remaining($orig), -self::remaining($credit));
        if ($amount <= 0) {
            return;
        }
        foreach ([[$originalId, $amount, 'Kvittad mot kreditfaktura ' . $credit['number']], [$creditId, -$amount, 'Kvittad mot faktura ' . $orig['number']]] as [$iid, $amt, $note]) {
            Db::insert('bookkeeping_invoice_payments', [
                'invoice_id' => $iid, 'tenant_id' => $tenantId, 'pay_date' => $date, 'amount_ore' => $amt,
                'account_number' => null, 'voucher_id' => null, 'note' => $note, 'created_by' => Auth::id(),
            ]);
            self::applyPaid($tenantId, $iid, $amt);
        }
    }

    /** Create a draft credit invoice for an issued invoice (all rows negated). */
    public static function createCredit(int $tenantId, int $id): int
    {
        $inv = self::find($tenantId, $id);
        if (!$inv || $inv['kind'] !== 'invoice' || $inv['status'] === 'draft') {
            throw new ValidationException('inv.error_credit_only_issued');
        }
        if (Db::value("SELECT id FROM bookkeeping_invoices WHERE tenant_id = ? AND credit_of_invoice_id = ? AND status = 'draft'", [$tenantId, $id])) {
            return (int) Db::value("SELECT id FROM bookkeeping_invoices WHERE tenant_id = ? AND credit_of_invoice_id = ? AND status = 'draft'", [$tenantId, $id]);
        }
        $rows = array_map(fn ($r) => [
            'product_id' => $r['product_id'],
            'description' => $r['description'],
            'quantity' => Money::toDecimal(-(int) $r['quantity_centi']),
            'unit' => $r['unit'],
            'price' => Money::toDecimal((int) $r['unit_price_ore']),
            'vat_rate' => (int) $r['vat_rate'],
            'account' => self::customAccount($r),
        ], $inv['rows']);
        $id2 = self::createDraft($tenantId, [
            'customer_id' => $inv['customer_id'],
            'invoice_date' => date('Y-m-d'),
            'payment_terms' => 0,
            'our_reference' => $inv['our_reference'],
            'their_reference' => $inv['their_reference'],
            'notes' => 'Kreditering av faktura ' . $inv['number'],
            'rows' => $rows,
        ], 'credit', $id);
        return $id2;
    }

    /** Mark as sent without e-mail (printed, sent by post or another channel). */
    public static function markSent(int $tenantId, int $id, string $to = ''): void
    {
        Db::update('bookkeeping_invoices', ['sent_at' => gmdate('Y-m-d H:i:s'), 'sent_to' => mb_substr($to, 0, 500)], ['id' => $id, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'invoice', $id, 'sent', null, ['to' => $to]);
    }

    // ---------------------------------------------------------------- PDF and e-mail

    /** Save the issued invoice's PDF on its booking voucher as verifikationsunderlag. */
    public static function attachPdf(int $tenantId, int $id): void
    {
        $inv = self::find($tenantId, $id);
        if (!$inv || !$inv['voucher_id']) {
            return;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'inv');
        try {
            file_put_contents($tmp, InvoicePdfService::render($tenantId, $inv));
            AttachmentService::store($tenantId, (int) $inv['voucher_id'], $tmp, InvoicePdfService::filename($inv));
        } finally {
            @unlink($tmp);
        }
    }

    /** Placeholders for the e-mail template. */
    public static function placeholders(int $tenantId, array $inv): array
    {
        $t = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $pay = array_filter([$t['bankgiro'] ? 'Bankgiro ' . $t['bankgiro'] : '', $t['plusgiro'] ? 'Plusgiro ' . $t['plusgiro'] : '', $t['iban'] ? 'IBAN ' . $t['iban'] : '']);
        $prev = \App\Core\I18n::locale();
        \App\Core\I18n::setLocale($inv['language'] ?: 'sv');
        $total = Money::format((int) $inv['total_ore']);
        \App\Core\I18n::setLocale($prev);
        return [
            '{number}' => (string) $inv['number'],
            '{company}' => $t['name'],
            '{customer}' => $inv['customer_name'],
            '{total}' => $total . ' ' . $inv['currency'],
            '{due_date}' => $inv['due_date'],
            '{ocr}' => $inv['ocr'],
            '{payment}' => implode(', ', $pay),
            '{link}' => $inv['public_token'] ? self::publicUrl($inv) : '',
        ];
    }

    public static function defaultEmail(string $lang, string $kind): array
    {
        if ($lang === 'en') {
            return $kind === 'credit'
                ? ['Credit note {number} from {company}', "Hello,\n\nHere is credit note {number} from {company}, amount {total}.\n\nView online: {link}\n\nKind regards\n{company}"]
                : ['Invoice {number} from {company}', "Hello,\n\nHere is invoice {number} from {company}.\n\nAmount due: {total}\nDue date: {due_date}\nPay to: {payment}\nReference (OCR): {ocr}\n\nView and download the invoice: {link}\n\nKind regards\n{company}"];
        }
        return $kind === 'credit'
            ? ['Kreditfaktura {number} från {company}', "Hej!\n\nHär kommer kreditfaktura {number} från {company} på {total}.\n\nVisa online: {link}\n\nVänliga hälsningar\n{company}"]
            : ['Faktura {number} från {company}', "Hej!\n\nHär kommer faktura {number} från {company}.\n\nAtt betala: {total}\nFörfallodag: {due_date}\nBetala till: {payment}\nOCR-nummer: {ocr}\n\nVisa och ladda ner fakturan: {link}\n\nVänliga hälsningar\n{company}"];
    }

    /** Subject and body for the send dialog, from the company template or the default, with placeholders filled in. */
    public static function emailDraft(int $tenantId, array $inv): array
    {
        $s = self::settings($tenantId);
        [$subject, $body] = self::defaultEmail($inv['language'] ?: 'sv', $inv['kind']);
        if ($inv['kind'] === 'invoice' && $s['email_subject'] !== '') {
            $subject = $s['email_subject'];
        }
        if ($inv['kind'] === 'invoice' && trim((string) $s['email_body']) !== '') {
            $body = (string) $s['email_body'];
        }
        $ph = self::placeholders($tenantId, $inv);
        // The customer's e-mail may have been added after the invoice was issued: fall back to the current one.
        $to = $inv['customer_email'];
        if ($to === '' && $inv['customer_id']) {
            $to = (string) (CustomerService::find($tenantId, (int) $inv['customer_id'])['email'] ?? '');
        }
        $attach = $inv['customer_id'] ? (bool) (CustomerService::find($tenantId, (int) $inv['customer_id'])['attach_pdf'] ?? false) : false;
        return ['to' => $to, 'attach_pdf' => $attach, 'subject' => strtr($subject, $ph), 'body' => strtr($body, $ph)];
    }

    /**
     * The HTML e-mail: the message the user wrote, an amount card, a big button to the invoice link,
     * the invoice details and the company footer. The line holding the link is left out (the button replaces it),
     * as are lines that only repeat the details shown in the card.
     * @return array{0:string,1:array} html, embedded images
     */
    public static function emailHtml(int $tenantId, array $inv, string $body, string $link): array
    {
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $embedded = [];
        $logoPath = (string) (self::settings($tenantId)['logo_path'] ?? '');
        $logoFile = $logoPath !== '' ? InvoicePdfService::logoDir() . '/' . basename($logoPath) : null;
        if ($logoFile && is_file($logoFile)) {
            $embedded[] = ['cid' => 'company-logo', 'content' => (string) file_get_contents($logoFile), 'name' => 'logo.' . pathinfo($logoFile, PATHINFO_EXTENSION), 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($logoFile) ?: 'image/png'];
        }
        $ph = self::placeholders($tenantId, $inv);
        $skip = array_filter([$link, $ph['{ocr}'], $ph['{due_date}'], $ph['{total}']]);
        $message = [];
        foreach (preg_split('/\R/', trim($body)) as $line) {
            foreach ($skip as $needle) {
                if ($needle !== '' && str_contains($line, $needle) && !str_contains($line, '{')) {
                    // Detail lines ("Att betala: …", "OCR-nummer: …") are shown in the card instead; keep normal sentences.
                    if (mb_strlen(trim(str_replace($needle, '', $line))) < 40) {
                        continue 2;
                    }
                }
            }
            if ($ph['{payment}'] !== '' && str_contains($line, $ph['{payment}']) && mb_strlen(trim(str_replace($ph['{payment}'], '', $line))) < 40) {
                continue;
            }
            $message[] = preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:#4f46e5">$1</a>', htmlspecialchars($line, ENT_QUOTES, 'UTF-8'));
        }
        // Collapse repeated blank lines left by removed detail lines.
        $message = array_values(array_filter($message, fn ($l, $i) => $l !== '' || ($i > 0 && $message[$i - 1] !== ''), ARRAY_FILTER_USE_BOTH));
        while ($message && end($message) === '') {
            array_pop($message);
        }
        $pay = [];
        foreach ([['bankgiro', 'Bankgiro'], ['plusgiro', 'Plusgiro'], ['iban', 'IBAN'], ['bic', 'BIC']] as [$k, $label]) {
            if ($tenant[$k]) {
                $pay[] = [$label, $tenant[$k]];
            }
        }
        $prev = \App\Core\I18n::locale();
        \App\Core\I18n::setLocale($inv['language'] ?: 'sv');
        try {
            $html = \App\Core\View::render('invoices/email', [
                'inv' => $inv, 'tenant' => $tenant, 'message' => $message, 'link' => $link,
                'pixel' => self::publicUrl($inv, '/p.gif'), 'logo' => (bool) $embedded, 'pay' => $pay,
            ], null);
        } finally {
            \App\Core\I18n::setLocale($prev);
        }
        return [$html, $embedded];
    }

    /** E-mail the invoice PDF. @return string[] recipients */
    public static function email(int $tenantId, int $id, string $to, string $subject, string $body, bool $attachPdf = false): array
    {
        $inv = self::find($tenantId, $id);
        if (!$inv) {
            throw new HttpException(404);
        }
        if ($inv['status'] === 'draft') {
            throw new ValidationException('inv.error_not_issued');
        }
        $recipients = CustomerService::emails($to);
        if (!$recipients) {
            throw new ValidationException('inv.error_no_email');
        }
        foreach ($recipients as $r) {
            if (!filter_var($r, FILTER_VALIDATE_EMAIL)) {
                throw new ValidationException('error.email');
            }
        }
        if (count($recipients) > 10) {
            throw new ValidationException('inv.error_no_email');
        }
        if (!$inv['public_token']) {
            $inv['public_token'] = bin2hex(random_bytes(16));
            Db::update('bookkeeping_invoices', ['public_token' => $inv['public_token']], ['id' => $id, 'tenant_id' => $tenantId]);
        }
        $link = self::publicUrl($inv);
        if (!str_contains($body, $link)) {
            $body = rtrim($body) . "\n\n" . ($inv['language'] === 'en' ? 'View and download the invoice: ' : 'Visa och ladda ner fakturan: ') . $link;
        }
        $body = mb_substr($body, 0, 10000);
        [$html, $embedded] = self::emailHtml($tenantId, $inv, $body, $link);
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $s = self::settings($tenantId);
        $bcc = $s['email_bcc_self'] && filter_var($tenant['email'], FILTER_VALIDATE_EMAIL) ? [$tenant['email']] : [];
        MailService::send(
            $recipients,
            mb_substr((!empty($tenant['is_test']) ? '[TEST] ' : '') . (trim($subject) ?: 'Faktura ' . $inv['number']), 0, 255),
            $body,
            $attachPdf ? [['name' => InvoicePdfService::filename($inv), 'content' => InvoicePdfService::render($tenantId, $inv), 'mime' => 'application/pdf']] : [],
            $tenant['name'],
            (string) $tenant['email'],
            $bcc,
            $html,
            $embedded
        );
        self::logEvent($inv + ['tenant_id' => $tenantId], 'emailed', implode(', ', $recipients) . ($attachPdf ? ' (+ PDF)' : ''));
        Db::update('bookkeeping_invoices', ['sent_at' => gmdate('Y-m-d H:i:s'), 'sent_to' => mb_substr(implode(', ', $recipients), 0, 500)], ['id' => $id, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'invoice', $id, 'emailed', null, ['to' => $recipients, 'subject' => $subject]);
        return $recipients;
    }

    // ---------------------------------------------------------------- delivery proof

    public static function publicUrl(array $inv, string $suffix = ''): string
    {
        return rtrim((string) \App\Core\App::config('app_url', ''), '/') . '/i/' . $inv['public_token'] . $suffix;
    }

    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $inv = Db::one("SELECT id, tenant_id FROM bookkeeping_invoices WHERE public_token = ? AND status <> 'draft'", [$token]);
        return $inv ? self::find((int) $inv['tenant_id'], (int) $inv['id']) : null;
    }

    public static function logEvent(array $inv, string $event, string $detail = ''): void
    {
        Db::insert('bookkeeping_invoice_events', [
            'invoice_id' => (int) $inv['id'],
            'tenant_id' => (int) $inv['tenant_id'],
            'event' => $event,
            'detail' => mb_substr($detail, 0, 500),
            'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    }

    public static function events(int $tenantId, int $id): array
    {
        return Db::all('SELECT * FROM bookkeeping_invoice_events WHERE tenant_id = ? AND invoice_id = ? ORDER BY id DESC', [$tenantId, $id]);
    }

    /** Link scanners (Outlook Safe Links, antivirus gateways) open links automatically; flag them so a scan is not taken for a person. */
    public static function looksAutomated(string $userAgent): bool
    {
        return $userAgent === '' || (bool) preg_match('/bot|crawl|spider|preview|scanner|safelinks|proofpoint|mimecast|barracuda|google-?image|yahoomailproxy|python|curl|wget|headless/i', $userAgent);
    }
}
