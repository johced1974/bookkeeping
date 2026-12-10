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
 * Leverantörsfakturor (supplier invoices): a register of received bills, each linked to the verifikat that books it.
 *
 *  - Faktureringsmetoden: the bill is booked when registered (cost + ingående moms / 2440, series D).
 *    Paying it books 2440 / bank in series E.
 *  - Kontantmetoden: the verifikat stays a draft until the bill is paid; paying it swaps 2440 for the bank account,
 *    dates it on the payment day and books it in series E.
 *
 * The editor sends the invoice fields with each autosave (syncFromEditor). Payments come from the list
 * ("Markera betald") or from a bank statement line that matches the bill (OCR, invoice number, amount + name).
 */
final class SupplierInvoiceService
{
    public const DEBT_ACCOUNT = 2440;
    public const DUE_SOON_DAYS = 7;

    public static function find(int $tenantId, int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
    }

    public static function forVoucher(int $tenantId, int $voucherId): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND voucher_id = ?', [$tenantId, $voucherId]);
    }

    public static function cashMethod(int $tenantId): bool
    {
        return Db::value('SELECT accounting_method FROM bookkeeping_tenants WHERE id = ?', [$tenantId]) === 'cash';
    }

    /**
     * Save the invoice fields sent by the voucher editor. $in null: nothing sent, leave as is.
     * $in['enabled'] false: the document is not a supplier invoice (an unpaid record is removed).
     */
    public static function syncFromEditor(int $tenantId, int $voucherId, ?array $in): ?array
    {
        if ($in === null) {
            return self::forVoucher($tenantId, $voucherId);
        }
        $existing = self::forVoucher($tenantId, $voucherId);
        if (empty($in['enabled']) || $in['enabled'] === 'false' || $in['enabled'] === '0') {
            if ($existing && $existing['status'] === 'unpaid') {
                Db::run('DELETE FROM bookkeeping_supplier_invoices WHERE id = ?', [$existing['id']]);
                Audit::log($tenantId, 'supplier_invoice', (int) $existing['id'], 'deleted', $existing, null);
            }
            return null;
        }
        $data = self::normalize($in);
        if ($data['total_ore'] === 0) {
            $data['total_ore'] = self::debtOf($tenantId, $voucherId);
        }
        if ($existing) {
            Db::update('bookkeeping_supplier_invoices', $data, ['id' => $existing['id']]);
            return self::find($tenantId, (int) $existing['id']);
        }
        $id = Db::insert('bookkeeping_supplier_invoices', $data + ['tenant_id' => $tenantId, 'voucher_id' => $voucherId, 'created_by' => Auth::id()]);
        Audit::log($tenantId, 'supplier_invoice', $id, 'created', null, $data + ['voucher_id' => $voucherId]);
        return self::find($tenantId, $id);
    }

    /** Editor/AI input → columns. Unparseable dates and amounts are left empty rather than rejected (drafts autosave). */
    public static function normalize(array $in): array
    {
        $date = function ($v): ?string {
            $v = trim((string) $v);
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return $d && $d->format('Y-m-d') === $v ? $v : null;
        };
        $amount = function ($v): int {
            try {
                return abs(Money::parse(is_float($v) ? number_format($v, 2, '.', '') : (string) ($v ?? '')) ?? 0);
            } catch (ValidationException) {
                return 0;
            }
        };
        $str = fn ($v, int $len) => mb_substr(trim((string) ($v ?? '')), 0, $len);
        $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($in['currency'] ?? '')) ?: 'SEK');
        return [
            'supplier_name' => $str($in['supplier'] ?? '', 191),
            'supplier_orgnr' => $str($in['orgnr'] ?? '', 20),
            'invoice_number' => $str($in['number'] ?? '', 64),
            'invoice_date' => $date($in['invoice_date'] ?? ''),
            'due_date' => $date($in['due_date'] ?? ''),
            'total_ore' => $amount($in['total'] ?? ''),
            'vat_ore' => $amount($in['vat'] ?? ''),
            'currency' => strlen($currency) === 3 ? $currency : 'SEK',
            'ocr' => mb_substr(preg_replace('/\s+/', '', (string) ($in['ocr'] ?? '')), 0, 64),
            'bankgiro' => $str($in['bankgiro'] ?? '', 20),
            'plusgiro' => $str($in['plusgiro'] ?? '', 20),
        ];
    }

    /** What the company owes on the bill in SEK: credit minus debit on 2440 in its verifikat. */
    public static function debtOf(int $tenantId, ?int $voucherId): int
    {
        if (!$voucherId) {
            return 0;
        }
        return (int) Db::value(
            'SELECT COALESCE(SUM(credit_ore - debit_ore), 0) FROM bookkeeping_voucher_rows WHERE tenant_id = ? AND voucher_id = ? AND account_number BETWEEN 2440 AND 2449',
            [$tenantId, $voucherId]
        );
    }

    /**
     * A payment that was undone outside this page (its verifikat reversed in the editor) makes the bill unpaid again.
     */
    public static function reconcile(int $tenantId): void
    {
        Db::run(
            "UPDATE bookkeeping_supplier_invoices s JOIN bookkeeping_vouchers p ON p.id = s.payment_voucher_id
             SET s.status = 'unpaid', s.paid_date = NULL, s.paid_account = NULL, s.payment_voucher_id = NULL
             WHERE s.tenant_id = ? AND s.status = 'paid' AND s.payment_voucher_id <> s.voucher_id AND p.reversed_by_voucher_id IS NOT NULL",
            [$tenantId]
        );
    }

    /**
     * Bills for the list. $f: status (all|unpaid|overdue|due_soon|paid|draft), from/to (Y-m-d, on date_field invoice|due),
     * q (supplier, invoice number, OCR), sort (supplier|number|invoice_date|due_date|amount|status), dir.
     */
    public static function list(int $tenantId, array $f = []): array
    {
        self::reconcile($tenantId);
        $sql = "SELECT s.*, v.status AS voucher_status, v.series, v.number AS voucher_number, v.reversed_by_voucher_id,
                       p.series AS pay_series, p.number AS pay_number,
                       (SELECT a.id FROM bookkeeping_attachments a WHERE a.voucher_id = s.voucher_id ORDER BY a.id LIMIT 1) AS attachment_id
                FROM bookkeeping_supplier_invoices s
                LEFT JOIN bookkeeping_vouchers v ON v.id = s.voucher_id
                LEFT JOIN bookkeeping_vouchers p ON p.id = s.payment_voucher_id
                WHERE s.tenant_id = ?";
        $p = [$tenantId];
        $today = date('Y-m-d');
        switch ($f['status'] ?? 'all') {
            case 'unpaid':
                $sql .= " AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL";
                break;
            case 'overdue':
                $sql .= " AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL AND s.due_date < ?";
                $p[] = $today;
                break;
            case 'due_soon':
                $sql .= " AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL AND s.due_date BETWEEN ? AND ?";
                array_push($p, $today, date('Y-m-d', strtotime('+' . self::DUE_SOON_DAYS . ' days')));
                break;
            case 'paid':
                $sql .= " AND s.status = 'paid'";
                break;
            case 'draft':
                $sql .= " AND v.status = 'draft' AND s.status = 'unpaid'";
                break;
        }
        $col = ($f['date_field'] ?? 'invoice') === 'due' ? 's.due_date' : 's.invoice_date';
        if (!empty($f['from'])) {
            $sql .= " AND $col >= ?";
            $p[] = $f['from'];
        }
        if (!empty($f['to'])) {
            $sql .= " AND $col <= ?";
            $p[] = $f['to'];
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $sql .= ' AND (s.supplier_name LIKE ? OR s.invoice_number LIKE ? OR s.ocr = ?)';
            array_push($p, '%' . $q . '%', '%' . $q . '%', preg_replace('/\s+/', '', $q));
        }
        $dir = ($f['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $order = match ($f['sort'] ?? 'due_date') {
            'supplier' => "s.supplier_name $dir",
            'number' => "s.invoice_number $dir",
            'invoice_date' => "s.invoice_date IS NULL, s.invoice_date $dir",
            'amount' => "s.total_ore $dir",
            'status' => "s.status $dir, s.due_date IS NULL, s.due_date",
            default => "s.due_date IS NULL, s.due_date $dir",
        };
        $rows = Db::all("$sql ORDER BY $order, s.id $dir", $p);
        foreach ($rows as &$r) {
            $r['state'] = self::state($r, $today);
        }
        return $rows;
    }

    /** paid | cancelled | draft (not booked yet) | overdue | due_soon | unpaid. */
    public static function state(array $r, ?string $today = null): string
    {
        $today ??= date('Y-m-d');
        if ($r['status'] === 'paid') {
            return 'paid';
        }
        if (!empty($r['reversed_by_voucher_id'])) {
            return 'cancelled';
        }
        if ($r['due_date'] && $r['due_date'] < $today) {
            return 'overdue';
        }
        if ($r['due_date'] && $r['due_date'] <= date('Y-m-d', strtotime($today . ' +' . self::DUE_SOON_DAYS . ' days'))) {
            return 'due_soon';
        }
        return ($r['voucher_status'] ?? '') === 'draft' ? 'draft' : 'unpaid';
    }

    /** For the dashboard and the menu: unpaid bills past due and due within a week. */
    public static function reminders(int $tenantId): array
    {
        try {
            self::reconcile($tenantId);
            $today = date('Y-m-d');
            $row = Db::one(
                "SELECT SUM(s.due_date < ?) AS overdue, COALESCE(SUM(CASE WHEN s.due_date < ? THEN s.total_ore END), 0) AS overdue_ore,
                        SUM(s.due_date BETWEEN ? AND ?) AS due_soon, COALESCE(SUM(CASE WHEN s.due_date BETWEEN ? AND ? THEN s.total_ore END), 0) AS due_soon_ore,
                        MIN(CASE WHEN s.due_date < ? THEN s.due_date END) AS oldest
                 FROM bookkeeping_supplier_invoices s LEFT JOIN bookkeeping_vouchers v ON v.id = s.voucher_id
                 WHERE s.tenant_id = ? AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL",
                [$today, $today, $today, $soon = date('Y-m-d', strtotime('+' . self::DUE_SOON_DAYS . ' days')), $today, $soon, $today, $tenantId]
            );
        } catch (\PDOException) {
            return ['overdue' => 0, 'overdue_ore' => 0, 'due_soon' => 0, 'due_soon_ore' => 0, 'oldest' => null]; // before migration 050
        }
        return ['overdue' => (int) $row['overdue'], 'overdue_ore' => (int) $row['overdue_ore'], 'due_soon' => (int) $row['due_soon'],
                'due_soon_ore' => (int) $row['due_soon_ore'], 'oldest' => $row['oldest']];
    }

    /** Totals for the list header: unpaid and overdue sums. */
    public static function totals(int $tenantId): array
    {
        $today = date('Y-m-d');
        $row = Db::one(
            "SELECT COUNT(*) AS unpaid, COALESCE(SUM(s.total_ore), 0) AS unpaid_ore,
                    SUM(s.due_date < ?) AS overdue, COALESCE(SUM(CASE WHEN s.due_date < ? THEN s.total_ore END), 0) AS overdue_ore
             FROM bookkeeping_supplier_invoices s LEFT JOIN bookkeeping_vouchers v ON v.id = s.voucher_id
             WHERE s.tenant_id = ? AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL",
            [$today, $today, $tenantId]
        );
        return array_map('intval', $row);
    }

    /**
     * Pay a bill: book the payment (series E) and mark it paid. $amountOre: what left the bank (default: the debt).
     * A small difference (≤ 10 kr) goes to 3740 öresutjämning; on a foreign-currency bill the difference is an
     * exchange gain/loss (3960/7960). Returns the payment voucher id.
     */
    public static function registerPayment(int $tenantId, int $id, string $date, int $bankAccount, ?int $amountOre = null, string $source = 'manual'): int
    {
        return Db::transaction(function () use ($tenantId, $id, $date, $bankAccount, $amountOre, $source) {
            $inv = Db::one('SELECT * FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$inv) {
                throw new HttpException(404);
            }
            if ($inv['status'] === 'paid') {
                throw new ValidationException('sinv.already_paid');
            }
            if (!isset(AccountService::map($tenantId)[$bankAccount])) {
                throw new ValidationException('error.unknown_account', ['account' => $bankAccount, 'row' => 1]);
            }
            $v = $inv['voucher_id'] ? VoucherService::find($tenantId, (int) $inv['voucher_id']) : null;
            if (!$v) {
                throw new ValidationException('sinv.no_voucher');
            }
            if ($v['reversed_by_voucher_id']) {
                throw new ValidationException('sinv.cancelled');
            }
            $debt = self::debtOf($tenantId, (int) $v['id']);
            if ($debt <= 0) {
                throw new ValidationException('sinv.no_debt');
            }
            $paid = $amountOre ?? $debt;
            $diffRows = self::differenceRows($tenantId, $paid - $debt, (string) $inv['currency']);
            $label = trim('Betalning lev.faktura ' . $inv['invoice_number'] . ' ' . $inv['supplier_name']);

            if ($v['status'] === 'draft' && self::cashMethod($tenantId)) {
                // Kontantmetoden: the bill is booked now, against the bank, on the payment day.
                $rows = [];
                foreach ($v['rows'] as $r) {
                    $isDebt = $r['account_number'] !== null && (int) $r['account_number'] >= 2440 && (int) $r['account_number'] <= 2449 && (int) $r['credit_ore'] > 0;
                    if ((int) $r['debit_ore'] === 0 && (int) $r['credit_ore'] === 0) {
                        continue;
                    }
                    $rows[] = [
                        'account' => $isDebt ? (string) $bankAccount : (string) $r['account_number'],
                        'description' => $r['description'],
                        'debit' => Money::toDecimal((int) $r['debit_ore']),
                        'credit' => Money::toDecimal((int) $r['credit_ore']),
                    ];
                }
                // The bank row carries what actually left the account.
                if ($paid !== $debt) {
                    foreach ($rows as &$row) {
                        if ($row['account'] === (string) $bankAccount) {
                            $row['credit'] = Money::toDecimal((int) (Money::parse($row['credit']) ?? 0) + $paid - $debt);
                            break;
                        }
                    }
                    unset($row);
                    $rows = array_merge($rows, $diffRows);
                }
                $series = VoucherSeries::pick($tenantId, VoucherSeries::SUPPLIER_PAYMENT);
                $save = VoucherService::save($tenantId, (int) $v['id'], [
                    'date' => $date, 'series' => $series, 'description' => $v['description'] !== '' ? $v['description'] : $label,
                    'participants' => (string) ($v['rep_participants'] ?? ''), 'purpose' => (string) ($v['rep_purpose'] ?? ''), 'rows' => $rows,
                ]);
                if (!$save['saved']) {
                    throw new ValidationException($save['errors'][0] ?? 'error.unbalanced');
                }
                VoucherService::post($tenantId, (int) $v['id']);
                $payId = (int) $v['id'];
            } else {
                if ($v['status'] === 'draft') {
                    // Faktureringsmetoden but the bill was never booked: book it first, then the payment.
                    VoucherService::post($tenantId, (int) $v['id']);
                }
                $rows = array_merge([
                    ['account' => (string) self::DEBT_ACCOUNT, 'description' => '', 'debit' => Money::toDecimal($debt), 'credit' => ''],
                    ['account' => (string) $bankAccount, 'description' => '', 'debit' => '', 'credit' => Money::toDecimal($paid)],
                ], $diffRows);
                $payId = VoucherService::createPosted($tenantId, [
                    'date' => $date, 'series' => VoucherSeries::pick($tenantId, VoucherSeries::SUPPLIER_PAYMENT),
                    'description' => mb_substr($label, 0, 255), 'rows' => $rows,
                ], $source === 'statement' ? 'statement' : 'supplier_invoice');
            }
            Db::update('bookkeeping_supplier_invoices', ['status' => 'paid', 'paid_date' => $date, 'paid_account' => $bankAccount, 'payment_voucher_id' => $payId], ['id' => $id]);
            Audit::log($tenantId, 'supplier_invoice', $id, 'paid', null, ['date' => $date, 'amount' => $paid, 'voucher_id' => $payId, 'source' => $source]);
            return $payId;
        });
    }

    /** Rows for paid − owed: rounding (≤ 10 kr) on 3740, currency difference on 7960/3960, else refused. */
    private static function differenceRows(int $tenantId, int $diff, string $currency): array
    {
        if ($diff === 0) {
            return [];
        }
        if ($currency !== 'SEK') {
            $acc = $diff > 0 ? 7960 : 3960;
        } elseif (abs($diff) <= 1000) {
            $acc = 3740;
        } else {
            throw new ValidationException('sinv.amount_mismatch', ['amount' => money(abs($diff))]);
        }
        return [['account' => (string) $acc, 'description' => '', 'debit' => $diff > 0 ? Money::toDecimal($diff) : '', 'credit' => $diff < 0 ? Money::toDecimal(-$diff) : '']];
    }

    /**
     * Undo a payment: the payment verifikat is reversed (rättelse) and the bill is unpaid again.
     * Kontantmetoden: the bill's own verifikat was the payment, so it is reversed and a new draft (on 2440) takes its place.
     */
    public static function undoPayment(int $tenantId, int $id): void
    {
        Db::transaction(function () use ($tenantId, $id) {
            $inv = Db::one('SELECT * FROM bookkeeping_supplier_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$inv || $inv['status'] !== 'paid' || !$inv['payment_voucher_id']) {
                throw new ValidationException('sinv.not_paid');
            }
            $pay = VoucherService::find($tenantId, (int) $inv['payment_voucher_id']);
            $today = date('Y-m-d');
            $date = FiscalYearService::forDate($tenantId, $today) ? $today : (string) $inv['paid_date'];
            if ($pay && !$pay['reversed_by_voucher_id']) {
                VoucherService::reverse($tenantId, (int) $pay['id'], $date);
            }
            $update = ['status' => 'unpaid', 'paid_date' => null, 'paid_account' => null, 'payment_voucher_id' => null];
            if ((int) $inv['payment_voucher_id'] === (int) $inv['voucher_id'] && $pay) {
                $bank = (int) $inv['paid_account'];
                $rows = [];
                foreach ($pay['rows'] as $r) {
                    if (in_array((int) $r['account_number'], [3740, 3960, 7960], true)) {
                        continue;
                    }
                    $isBank = (int) $r['account_number'] === $bank && (int) $r['credit_ore'] > 0;
                    $rows[] = ['account' => $isBank ? (string) self::DEBT_ACCOUNT : (string) $r['account_number'], 'description' => $r['description'],
                               'debit' => Money::toDecimal((int) $r['debit_ore']), 'credit' => Money::toDecimal((int) $r['credit_ore'])];
                }
                // Rebalance the 2440 row against the cost rows (the bank row may have carried a rounding difference).
                $d = $c = 0;
                foreach ($rows as $r) {
                    $d += Money::parse($r['debit']) ?? 0;
                    $c += Money::parse($r['credit']) ?? 0;
                }
                foreach ($rows as &$r) {
                    if ($r['account'] === (string) self::DEBT_ACCOUNT) {
                        $r['credit'] = Money::toDecimal((Money::parse($r['credit']) ?? 0) + $d - $c);
                        break;
                    }
                }
                unset($r);
                $newId = VoucherService::createDraft($tenantId, [
                    'date' => $inv['invoice_date'] && FiscalYearService::forDate($tenantId, (string) $inv['invoice_date']) ? $inv['invoice_date'] : $date,
                    'series' => VoucherSeries::pick($tenantId, VoucherSeries::SUPPLIER_INVOICE),
                    'description' => $pay['description'], 'rows' => $rows,
                ], true);
                Db::run('UPDATE bookkeeping_attachments SET voucher_id = ? WHERE tenant_id = ? AND voucher_id = ?', [$newId, $tenantId, $pay['id']]);
                $update['voucher_id'] = $newId;
            }
            Db::update('bookkeeping_supplier_invoices', $update, ['id' => $id]);
            Audit::log($tenantId, 'supplier_invoice', $id, 'payment_undone', null, ['voucher_id' => $inv['payment_voucher_id']]);
        });
    }

    /**
     * The unpaid bill a bank withdrawal pays. Strong: the bill's OCR or invoice number in the text/reference, or the
     * exact amount to a supplier named in the text. Weaker: the exact amount alone (one candidate).
     * Returns ['invoice', 'how', 'confident'] or null.
     */
    public static function matchPayment(int $tenantId, array $l): ?array
    {
        $amount = -(int) $l['amount_ore'];
        if ($amount <= 0) {
            return null;
        }
        try {
            $open = Db::all(
                "SELECT s.*, (SELECT COALESCE(SUM(r.credit_ore - r.debit_ore), 0) FROM bookkeeping_voucher_rows r WHERE r.voucher_id = s.voucher_id AND r.account_number BETWEEN 2440 AND 2449) AS debt
                 FROM bookkeeping_supplier_invoices s JOIN bookkeeping_vouchers v ON v.id = s.voucher_id
                 WHERE s.tenant_id = ? AND s.status = 'unpaid' AND v.reversed_by_voucher_id IS NULL ORDER BY s.due_date, s.id LIMIT 1000",
                [$tenantId]
            );
        } catch (\PDOException) {
            return null;
        }
        if (!$open) {
            return null;
        }
        $hay = $l['text'] . ' ' . ($l['reference'] ?? '') . ' ' . ($l['counterparty'] ?? '');
        $digits = ' ' . preg_replace('/\D+/', ' ', $hay) . ' ';
        $words = ' ' . mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $hay)) . ' ';
        $named = function (array $s) use ($words): bool {
            $name = mb_strtolower((string) preg_replace('/\b(ab|aktiebolag|hb|kb|ek för|sverige|sweden)\b/iu', ' ', (string) $s['supplier_name']));
            $parts = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name) ?: [], fn ($w) => mb_strlen($w) >= 3);
            return $parts && (bool) array_filter($parts, fn ($w) => str_contains($words, ' ' . $w . ' '));
        };
        $byRef = array_values(array_filter($open, fn ($s) => (strlen($s['ocr']) >= 4 && str_contains($digits, ' ' . $s['ocr'] . ' '))
            || (strlen(preg_replace('/\D/', '', $s['invoice_number'])) >= 4 && preg_replace('/\D/', '', $s['invoice_number']) === $s['invoice_number'] && str_contains($digits, ' ' . $s['invoice_number'] . ' '))));
        if (count($byRef) === 1) {
            return ['invoice' => $byRef[0], 'how' => 'reference', 'confident' => abs((int) $byRef[0]['debt'] - $amount) <= 1000 || $byRef[0]['currency'] !== 'SEK'];
        }
        $exact = array_values(array_filter($open, fn ($s) => (int) $s['debt'] === $amount));
        $exactNamed = array_values(array_filter($exact, $named));
        if (count($exactNamed) === 1) {
            return ['invoice' => $exactNamed[0], 'how' => 'amount_name', 'confident' => true];
        }
        if (count($exact) === 1) {
            return ['invoice' => $exact[0], 'how' => 'amount', 'confident' => false];
        }
        return null;
    }

    /** Values for the editor's invoice panel. */
    public static function editorState(?array $s): array
    {
        if (!$s) {
            return ['enabled' => false];
        }
        return [
            'enabled' => true, 'id' => (int) $s['id'], 'supplier' => $s['supplier_name'], 'orgnr' => $s['supplier_orgnr'],
            'number' => $s['invoice_number'], 'invoice_date' => (string) $s['invoice_date'], 'due_date' => (string) $s['due_date'],
            'total' => $s['total_ore'] ? Money::format((int) $s['total_ore']) : '', 'vat' => $s['vat_ore'] ? Money::format((int) $s['vat_ore']) : '',
            'currency' => $s['currency'], 'ocr' => $s['ocr'], 'bankgiro' => $s['bankgiro'], 'plusgiro' => $s['plusgiro'],
            'status' => $s['status'], 'paid_date' => (string) $s['paid_date'], 'payment_voucher_id' => $s['payment_voucher_id'] ? (int) $s['payment_voucher_id'] : null,
        ];
    }
}
