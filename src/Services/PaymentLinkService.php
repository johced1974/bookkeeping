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
 * Links between money in or out of the bank and the invoices it pays, made by hand when the automatic
 * matching (OCR, invoice number, amount + name) did not find them.
 *
 *  - A payment nobody can place yet is booked on 2999 OBS-konto (bank / 2999). It shows up under
 *    "Omatchade betalningar" until it is linked.
 *  - Linking a 2999 payment to an invoice books a clearing verifikat: 2440 / 2999 for a supplier invoice
 *    (series E), 2999 / 1510 for a customer invoice (series C). The invoice is marked paid.
 *  - A payment already booked against 2440 or 1510 is only linked: nothing new is booked.
 *
 * linksFor() shows every connection of a verifikat both ways, including the automatic ones.
 */
final class PaymentLinkService
{
    public const SUSPENSE = 2999;

    /** Money in (+) or out (−) of bank accounts 1900–1989 in a verifikat. */
    public static function bankAmount(array $v): int
    {
        $sum = 0;
        foreach ($v['rows'] as $r) {
            $a = (int) $r['account_number'];
            if ($a >= 1900 && $a <= 1989) {
                $sum += (int) $r['debit_ore'] - (int) $r['credit_ore'];
            }
        }
        return $sum;
    }

    private static function balanceOn(array $v, int $from, int $to): int
    {
        $sum = 0;
        foreach ($v['rows'] as $r) {
            $a = (int) $r['account_number'];
            if ($a >= $from && $a <= $to) {
                $sum += (int) $r['debit_ore'] - (int) $r['credit_ore'];
            }
        }
        return $sum;
    }

    /** What the payment verifikat can be linked through: suspense (2999), supplier (2440 debit), customer (1510 credit), or null. */
    public static function linkable(int $tenantId, array $v): ?array
    {
        if ($v['status'] !== 'posted' || $v['reversed_by_voucher_id'] || $v['reverses_voucher_id']) {
            return null;
        }
        if (Db::value('SELECT 1 FROM bookkeeping_payment_links WHERE tenant_id = ? AND (payment_voucher_id = ? OR clearing_voucher_id = ?)', [$tenantId, $v['id'], $v['id']])) {
            return null;
        }
        $bank = self::bankAmount($v);
        if ($bank === 0) {
            return null;
        }
        $susp = self::balanceOn($v, self::SUSPENSE, self::SUSPENSE);
        if ($susp !== 0) {
            return ['via' => 'suspense', 'direction' => $bank > 0 ? 'in' : 'out', 'amount' => abs($susp)];
        }
        $sup = self::balanceOn($v, 2440, 2449);
        if ($sup > 0 && $bank < 0 && !Db::value('SELECT 1 FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND (payment_voucher_id = ? OR voucher_id = ?)', [$tenantId, $v['id'], $v['id']])) {
            return ['via' => 'supplier', 'direction' => 'out', 'amount' => $sup];
        }
        $rec = -self::balanceOn($v, 1510, 1519);
        if ($rec > 0 && $bank > 0 && !Db::value('SELECT 1 FROM bookkeeping_invoice_payments WHERE tenant_id = ? AND voucher_id = ?', [$tenantId, $v['id']])) {
            return ['via' => 'customer', 'direction' => 'in', 'amount' => $rec];
        }
        return null;
    }

    /** Open invoices a payment verifikat could pay, closest amount first. */
    public static function invoiceCandidates(int $tenantId, int $voucherId): array
    {
        $v = VoucherService::find($tenantId, $voucherId);
        $l = $v ? self::linkable($tenantId, $v) : null;
        if (!$l) {
            return [];
        }
        $out = [];
        if ($l['direction'] === 'out' && $l['via'] !== 'customer') {
            foreach (SupplierInvoiceService::list($tenantId, ['status' => 'unpaid']) as $s) {
                $debt = SupplierInvoiceService::debtOf($tenantId, (int) $s['voucher_id']);
                if ($s['state'] === 'cancelled' || $debt <= 0) {
                    continue;
                }
                $out[] = ['type' => 'supplier', 'id' => (int) $s['id'], 'name' => $s['supplier_name'], 'number' => $s['invoice_number'],
                          'date' => (string) $s['invoice_date'], 'due' => (string) $s['due_date'], 'amount' => $debt,
                          'voucher' => $s['voucher_status'] === 'posted' ? $s['series'] . $s['voucher_number'] : ''];
            }
        }
        if ($l['direction'] === 'in' && $l['via'] !== 'supplier') {
            foreach (Db::all("SELECT i.id, i.number, i.customer_name, i.invoice_date, i.due_date, i.total_ore - i.paid_ore AS remaining, v.series, v.number AS vnum
                              FROM bookkeeping_invoices i LEFT JOIN bookkeeping_vouchers v ON v.id = i.voucher_id
                              WHERE i.tenant_id = ? AND i.kind = 'invoice' AND i.status = 'issued' AND i.total_ore > i.paid_ore", [$tenantId]) as $i) {
                $out[] = ['type' => 'customer', 'id' => (int) $i['id'], 'name' => (string) $i['customer_name'], 'number' => (string) $i['number'],
                          'date' => (string) $i['invoice_date'], 'due' => (string) $i['due_date'], 'amount' => (int) $i['remaining'],
                          'voucher' => $i['series'] ? $i['series'] . $i['vnum'] : ''];
            }
        }
        usort($out, fn ($a, $b) => abs($a['amount'] - $l['amount']) <=> abs($b['amount'] - $l['amount']) ?: strcmp($a['date'], $b['date']));
        return array_map(fn ($c) => $c + ['exact' => $c['amount'] === $l['amount']], $out);
    }

    /** Booked payments (bank verifikat not yet linked) that could pay an invoice, closest amount first. */
    public static function paymentCandidates(int $tenantId, string $type, int $id): array
    {
        if ($type === 'supplier') {
            $s = SupplierInvoiceService::find($tenantId, $id);
            if (!$s || $s['status'] !== 'unpaid') {
                return [];
            }
            $amount = SupplierInvoiceService::debtOf($tenantId, (int) $s['voucher_id']) ?: (int) $s['total_ore'];
            $direction = 'out';
        } else {
            $i = Db::one("SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? AND status = 'issued'", [$tenantId, $id]);
            if (!$i) {
                return [];
            }
            $amount = (int) $i['total_ore'] - (int) $i['paid_ore'];
            $direction = 'in';
        }
        // Posted verifikat with a bank row and a row on 2999, 2440 or 1510.
        $ids = Db::all(
            "SELECT DISTINCT v.id FROM bookkeeping_vouchers v JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id
             WHERE v.tenant_id = ? AND v.status = 'posted' AND v.reversed_by_voucher_id IS NULL AND v.reverses_voucher_id IS NULL
               AND (r.account_number = ? OR r.account_number BETWEEN 2440 AND 2449 OR r.account_number BETWEEN 1510 AND 1519)
             ORDER BY v.voucher_date DESC, v.id DESC LIMIT 400",
            [$tenantId, self::SUSPENSE]
        );
        $out = [];
        foreach ($ids as $row) {
            $v = VoucherService::find($tenantId, (int) $row['id']);
            $l = self::linkable($tenantId, $v);
            if (!$l || $l['direction'] !== $direction || ($type === 'supplier' && $l['via'] === 'customer') || ($type === 'customer' && $l['via'] === 'supplier')) {
                continue;
            }
            $out[] = ['voucher_id' => (int) $v['id'], 'label' => VoucherService::label($v), 'date' => $v['voucher_date'], 'text' => (string) $v['description'],
                      'amount' => $l['amount'], 'via' => $l['via'], 'exact' => $l['amount'] === $amount];
        }
        usort($out, fn ($a, $b) => abs($a['amount'] - $amount) <=> abs($b['amount'] - $amount) ?: strcmp($b['date'], $a['date']));
        return array_slice($out, 0, 50);
    }

    /** Link a payment verifikat to a supplier ('supplier') or customer ('customer') invoice. Returns the link id. */
    public static function link(int $tenantId, int $voucherId, string $type, int $invoiceId): int
    {
        return Db::transaction(function () use ($tenantId, $voucherId, $type, $invoiceId) {
            $v = VoucherService::find($tenantId, $voucherId);
            if (!$v) {
                throw new HttpException(404);
            }
            $l = self::linkable($tenantId, $v);
            if (!$l) {
                throw new ValidationException('link.not_linkable');
            }
            $bankAcc = null;
            foreach ($v['rows'] as $r) {
                if ((int) $r['account_number'] >= 1900 && (int) $r['account_number'] <= 1989) {
                    $bankAcc = (int) $r['account_number'];
                    break;
                }
            }
            self::ensureSuspenseAccount($tenantId);
            $link = ['tenant_id' => $tenantId, 'payment_voucher_id' => $voucherId, 'amount_ore' => $l['amount'], 'created_by' => Auth::id()];
            if ($type === 'supplier') {
                if ($l['direction'] !== 'out' || $l['via'] === 'customer') {
                    throw new ValidationException('link.wrong_direction');
                }
                $s = SupplierInvoiceService::find($tenantId, $invoiceId) ?? throw new HttpException(404);
                $link['supplier_invoice_id'] = $invoiceId;
                if ($l['via'] === 'suspense') {
                    // 2440 / 2999: the bill is paid with the money parked on the OBS-konto.
                    $link['clearing_voucher_id'] = SupplierInvoiceService::registerPayment($tenantId, $invoiceId, $v['voucher_date'], self::SUSPENSE, $l['amount'], 'link');
                } else {
                    $debt = SupplierInvoiceService::debtOf($tenantId, (int) $s['voucher_id']);
                    if ($s['status'] !== 'unpaid') {
                        throw new ValidationException('sinv.already_paid');
                    }
                    if ($debt !== $l['amount']) {
                        throw new ValidationException('link.amount_differs', ['paid' => money($l['amount']), 'invoice' => money($debt)]);
                    }
                    $iv = VoucherService::find($tenantId, (int) $s['voucher_id']);
                    if ($iv && $iv['status'] === 'draft') {
                        VoucherService::post($tenantId, (int) $iv['id']);
                    }
                    Db::update('bookkeeping_supplier_invoices', ['status' => 'paid', 'paid_date' => $v['voucher_date'], 'paid_account' => $bankAcc, 'payment_voucher_id' => $voucherId], ['id' => $invoiceId, 'tenant_id' => $tenantId]);
                    Audit::log($tenantId, 'supplier_invoice', $invoiceId, 'paid', null, ['voucher_id' => $voucherId, 'source' => 'link']);
                }
            } else {
                if ($l['direction'] !== 'in' || $l['via'] === 'supplier') {
                    throw new ValidationException('link.wrong_direction');
                }
                $link['invoice_id'] = $invoiceId;
                if ($l['via'] === 'suspense') {
                    // 2999 / 1510 (registerPayment books the "bank" side on the OBS-konto).
                    $pid = InvoiceService::registerPayment($tenantId, $invoiceId, $v['voucher_date'], $l['amount'], self::SUSPENSE, 'Kopplad betalning ' . VoucherService::label($v));
                    $link['invoice_payment_id'] = $pid;
                    $link['clearing_voucher_id'] = (int) Db::value('SELECT voucher_id FROM bookkeeping_invoice_payments WHERE id = ?', [$pid]);
                } else {
                    $link['invoice_payment_id'] = InvoiceService::attachPayment($tenantId, $invoiceId, $v['voucher_date'], $l['amount'], $voucherId, $bankAcc, 'Kopplad betalning ' . VoucherService::label($v));
                }
            }
            $id = Db::insert('bookkeeping_payment_links', $link);
            Audit::log($tenantId, 'voucher', $voucherId, 'payment_linked', null, $link);
            return $id;
        });
    }

    /** Undo a manual link: the clearing verifikat (if any) is reversed and the invoice is open again. */
    public static function unlink(int $tenantId, int $linkId): void
    {
        Db::transaction(function () use ($tenantId, $linkId) {
            $link = Db::one('SELECT * FROM bookkeeping_payment_links WHERE tenant_id = ? AND id = ?', [$tenantId, $linkId]) ?? throw new HttpException(404);
            if ($link['supplier_invoice_id']) {
                $s = SupplierInvoiceService::find($tenantId, (int) $link['supplier_invoice_id']);
                if ($s && $s['status'] === 'paid') {
                    if ($link['clearing_voucher_id']) {
                        SupplierInvoiceService::undoPayment($tenantId, (int) $s['id']);
                    } else {
                        Db::update('bookkeeping_supplier_invoices', ['status' => 'unpaid', 'paid_date' => null, 'paid_account' => null, 'payment_voucher_id' => null], ['id' => $s['id']]);
                        Audit::log($tenantId, 'supplier_invoice', (int) $s['id'], 'payment_undone', null, ['voucher_id' => $link['payment_voucher_id']]);
                    }
                }
            } elseif ($link['invoice_id']) {
                if ($link['clearing_voucher_id']) {
                    $cv = VoucherService::find($tenantId, (int) $link['clearing_voucher_id']);
                    if ($cv && !$cv['reversed_by_voucher_id']) {
                        $today = date('Y-m-d');
                        VoucherService::reverse($tenantId, (int) $cv['id'], FiscalYearService::forDate($tenantId, $today) ? $today : $cv['voucher_date']);
                    }
                }
                if ($link['invoice_payment_id']) {
                    InvoiceService::detachPayment($tenantId, (int) $link['invoice_payment_id']);
                }
            }
            Db::run('DELETE FROM bookkeeping_payment_links WHERE id = ?', [$linkId]);
            Audit::log($tenantId, 'voucher', (int) $link['payment_voucher_id'], 'payment_unlinked', $link, null);
        });
    }

    /**
     * Everything a verifikat is connected to, both ways: [{label, voucher_id, url, text, link_id|null}].
     * Covers supplier invoices (D ↔ E/payment), customer invoices (B ↔ C/payment) and manual links (payment ↔ clearing).
     */
    public static function linksFor(int $tenantId, int $voucherId): array
    {
        $out = [];
        $vlabel = function (?int $id) use ($tenantId): ?array {
            if (!$id) {
                return null;
            }
            $v = Db::one('SELECT id, series, number, status, voucher_date FROM bookkeeping_vouchers WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
            return $v ? ['id' => (int) $v['id'], 'label' => $v['status'] === 'posted' ? $v['series'] . $v['number'] : \App\Core\I18n::get('vouchers.status_draft'), 'date' => $v['voucher_date']] : null;
        };
        $manual = Db::all('SELECT * FROM bookkeeping_payment_links WHERE tenant_id = ? AND (payment_voucher_id = ? OR clearing_voucher_id = ?)', [$tenantId, $voucherId, $voucherId]);
        $manualBySinv = $manualByInv = [];
        foreach ($manual as $m) {
            if ($m['supplier_invoice_id']) {
                $manualBySinv[(int) $m['supplier_invoice_id']] = $m;
            }
            if ($m['invoice_id']) {
                $manualByInv[(int) $m['invoice_id']] = $m;
            }
        }
        // Supplier invoices: this is the bill, its payment, or a manually linked payment/clearing.
        $sids = array_map('intval', array_column(Db::all('SELECT id FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND (voucher_id = ? OR payment_voucher_id = ?)', [$tenantId, $voucherId, $voucherId]), 'id'));
        foreach (array_unique(array_merge($sids, array_keys($manualBySinv))) as $sid) {
            $s = SupplierInvoiceService::find($tenantId, $sid);
            if (!$s) {
                continue;
            }
            $name = trim($s['supplier_name'] . ' ' . $s['invoice_number']);
            $m = $manualBySinv[$sid] ?? Db::one('SELECT * FROM bookkeeping_payment_links WHERE tenant_id = ? AND supplier_invoice_id = ? ORDER BY id DESC LIMIT 1', [$tenantId, $sid]);
            if ((int) $s['voucher_id'] !== $voucherId && ($iv = $vlabel((int) $s['voucher_id']))) {
                $out[] = ['kind' => 'supplier_invoice', 'voucher' => $iv, 'text' => $name, 'link_id' => $m && (int) $m['payment_voucher_id'] === $voucherId ? (int) $m['id'] : null];
            }
            if ($s['status'] === 'paid') {
                $payIds = array_filter([$m ? (int) $m['payment_voucher_id'] : null, $m ? (int) $m['clearing_voucher_id'] : (int) $s['payment_voucher_id']]);
                foreach (array_unique($payIds) as $pid) {
                    if ($pid !== $voucherId && $pid !== (int) $s['voucher_id'] && ($pv = $vlabel($pid))) {
                        $out[] = ['kind' => $m && $pid === (int) $m['clearing_voucher_id'] ? 'clearing' : 'payment', 'voucher' => $pv, 'text' => $name, 'link_id' => null];
                    }
                }
            }
        }
        // Customer invoices: this is the invoice voucher, a payment of it, or a manual link.
        $iids = array_map('intval', array_column(Db::all(
            'SELECT id FROM bookkeeping_invoices WHERE tenant_id = ? AND voucher_id = ? UNION SELECT invoice_id FROM bookkeeping_invoice_payments WHERE tenant_id = ? AND voucher_id = ?',
            [$tenantId, $voucherId, $tenantId, $voucherId]
        ), 'id'));
        foreach (array_unique(array_merge($iids, array_keys($manualByInv))) as $iid) {
            $i = Db::one('SELECT id, number, customer_name, voucher_id FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, $iid]);
            if (!$i) {
                continue;
            }
            $name = trim('Faktura ' . $i['number'] . ' ' . $i['customer_name']);
            $m = $manualByInv[$iid] ?? null;
            if ((int) $i['voucher_id'] !== $voucherId && ($iv = $vlabel((int) $i['voucher_id']))) {
                $out[] = ['kind' => 'customer_invoice', 'voucher' => $iv, 'text' => $name, 'invoice_id' => $iid, 'link_id' => $m && (int) $m['payment_voucher_id'] === $voucherId ? (int) $m['id'] : null];
            }
            foreach (Db::all('SELECT voucher_id FROM bookkeeping_invoice_payments WHERE tenant_id = ? AND invoice_id = ?', [$tenantId, $iid]) as $p) {
                $pid = (int) $p['voucher_id'];
                if ($pid && $pid !== $voucherId && ($pv = $vlabel($pid))) {
                    $out[] = ['kind' => $m && $pid === (int) $m['clearing_voucher_id'] ? 'clearing' : 'payment', 'voucher' => $pv, 'text' => $name, 'link_id' => null];
                }
            }
            // A manual 2999 link: the clearing voucher also points back to the bank payment.
            foreach (Db::all('SELECT * FROM bookkeeping_payment_links WHERE tenant_id = ? AND invoice_id = ? AND clearing_voucher_id = ?', [$tenantId, $iid, $voucherId]) as $mm) {
                if ($pv = $vlabel((int) $mm['payment_voucher_id'])) {
                    $out[] = ['kind' => 'payment', 'voucher' => $pv, 'text' => $name, 'link_id' => null];
                }
            }
        }
        // Supplier clearing voucher → the bank payment it settles.
        foreach (Db::all('SELECT * FROM bookkeeping_payment_links WHERE tenant_id = ? AND clearing_voucher_id = ? AND supplier_invoice_id IS NOT NULL', [$tenantId, $voucherId]) as $mm) {
            if ($pv = $vlabel((int) $mm['payment_voucher_id'])) {
                $out[] = ['kind' => 'payment', 'voucher' => $pv, 'text' => '', 'link_id' => null];
            }
        }
        // Unique by voucher + kind.
        $seen = [];
        return array_values(array_filter($out, function ($x) use (&$seen) {
            $k = $x['kind'] . ':' . $x['voucher']['id'];
            if (isset($seen[$k])) {
                return false;
            }
            return $seen[$k] = true;
        }));
    }

    /** Payments parked on the OBS-konto and not yet linked: [{voucher, amount (+in/−out), label, date, text}]. */
    public static function unmatched(int $tenantId): array
    {
        try {
            $rows = Db::all(
                "SELECT v.id, SUM(r.debit_ore - r.credit_ore) AS bal FROM bookkeeping_vouchers v JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id AND r.account_number = ?
                 WHERE v.tenant_id = ? AND v.status = 'posted' AND v.reversed_by_voucher_id IS NULL AND v.reverses_voucher_id IS NULL
                   AND NOT EXISTS (SELECT 1 FROM bookkeeping_payment_links p WHERE p.tenant_id = v.tenant_id AND (p.payment_voucher_id = v.id OR p.clearing_voucher_id = v.id))
                 GROUP BY v.id HAVING bal <> 0 ORDER BY v.voucher_date, v.id",
                [self::SUSPENSE, $tenantId]
            );
        } catch (\PDOException) {
            return []; // before migration 051
        }
        $out = [];
        foreach ($rows as $r) {
            $v = VoucherService::find($tenantId, (int) $r['id']);
            $bank = self::bankAmount($v);
            if ($bank === 0) {
                continue; // e.g. a manual move between 2999 and another account
            }
            $out[] = ['id' => (int) $v['id'], 'label' => VoucherService::label($v), 'date' => $v['voucher_date'], 'text' => (string) $v['description'], 'amount' => $bank];
        }
        return $out;
    }

    /** Balance on the OBS-konto over all posted verifikat (should be 0 when everything is matched). */
    public static function suspenseBalance(int $tenantId): int
    {
        return (int) Db::value("SELECT COALESCE(SUM(r.debit_ore - r.credit_ore), 0) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
                                WHERE v.tenant_id = ? AND v.status = 'posted' AND r.account_number = ?", [$tenantId, self::SUSPENSE]);
    }

    /** Make sure the company has the OBS-konto (companies created before migration 051 get it from the migration). */
    public static function ensureSuspenseAccount(int $tenantId): void
    {
        Db::run("INSERT IGNORE INTO bookkeeping_accounts (tenant_id, number, name_sv, name_en) VALUES (?, ?, 'OBS-konto (omatchade betalningar)', 'Suspense account (unmatched payments)')", [$tenantId, self::SUSPENSE]);
    }
}
