<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Money;
use App\Core\ValidationException;

/**
 * Momsdeklaration (Swedish VAT return). Each account can map to one box (ruta).
 * Amounts are reported in whole kronor (öre are dropped), box 49 is computed from the rounded boxes.
 * The box structure matches Skatteverket's form so it can be exported (eSKD) in a later phase.
 */
final class VatReportService
{
    /** Boxes whose amount is debit minus credit (purchases and input VAT). All others are credit minus debit. */
    private const DEBIT_BOXES = ['20', '21', '22', '23', '24', '48', '50'];
    public const OUTPUT_VAT_BOXES = ['10', '11', '12', '30', '31', '32', '60', '61', '62'];

    public const SECTIONS = [
        'A' => ['05', '06', '07', '08'],
        'B' => ['10', '11', '12'],
        'C' => ['20', '21', '22', '23', '24'],
        'D' => ['30', '31', '32'],
        'H' => ['50'],
        'I' => ['60', '61', '62'],
        'E' => ['35', '36', '37', '38', '39', '40', '41', '42'],
        'F' => ['48'],
        'G' => ['49'],
    ];

    /**
     * @return array{boxes: array<string,int>, exact: array<string,int>, accounts: array, to_pay_ore: int}
     *   boxes = whole kronor per box; exact = öre per box; accounts = per-account breakdown.
     */
    public static function compute(int $tenantId, string $from, string $to): array
    {
        $rows = Db::all(
            'SELECT a.number, a.name_sv, a.name_en, a.vat_box, SUM(r.debit_ore) AS d, SUM(r.credit_ore) AS c
             FROM bookkeeping_voucher_rows r
             JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             JOIN bookkeeping_accounts a ON a.tenant_id = v.tenant_id AND a.number = r.account_number
             WHERE v.tenant_id = ? AND v.status = \'posted\' AND v.voucher_date BETWEEN ? AND ? AND a.vat_box IS NOT NULL
             GROUP BY a.number, a.name_sv, a.name_en, a.vat_box ORDER BY a.number',
            [$tenantId, $from, $to]
        );
        $exact = [];
        $accounts = [];
        foreach ($rows as $r) {
            $box = $r['vat_box'];
            $amount = in_array($box, self::DEBIT_BOXES, true) ? (int) $r['d'] - (int) $r['c'] : (int) $r['c'] - (int) $r['d'];
            $exact[$box] = ($exact[$box] ?? 0) + $amount;
            $accounts[] = $r + ['box' => $box, 'amount' => $amount];
        }
        $boxes = [];
        foreach ($exact as $box => $ore) {
            $boxes[$box] = intdiv($ore, 100); // drop öre, toward zero
        }
        $out = 0;
        foreach (self::OUTPUT_VAT_BOXES as $b) {
            $out += $boxes[$b] ?? 0;
        }
        $boxes['49'] = $out - ($boxes['48'] ?? 0);
        ksort($boxes, SORT_STRING);
        return ['boxes' => $boxes, 'exact' => $exact, 'accounts' => $accounts, 'to_pay_ore' => $boxes['49'] * 100];
    }

    /** Balances (credit positive) of the VAT accounts in the period, used for the settlement voucher. */
    private static function vatAccountBalances(int $tenantId, string $from, string $to): array
    {
        $boxes = array_merge(self::OUTPUT_VAT_BOXES, ['48']);
        $in = implode(',', array_fill(0, count($boxes), '?'));
        return Db::all(
            "SELECT r.account_number, SUM(r.credit_ore - r.debit_ore) AS bal
             FROM bookkeeping_voucher_rows r
             JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             JOIN bookkeeping_accounts a ON a.tenant_id = v.tenant_id AND a.number = r.account_number
             WHERE v.tenant_id = ? AND v.status = 'posted' AND v.voucher_date BETWEEN ? AND ? AND a.vat_box IN ($in)
               AND v.source <> 'vat_settlement'
             GROUP BY r.account_number HAVING bal <> 0 ORDER BY r.account_number",
            [$tenantId, $from, $to, ...$boxes]
        );
    }

    public static function existingReturn(int $tenantId, string $from, string $to): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_vat_returns WHERE tenant_id = ? AND period_start = ? AND period_end = ?', [$tenantId, $from, $to]);
    }

    /**
     * Book the VAT settlement (momsavräkning): zero each VAT account against 2650,
     * with öre rounding to 3740. Saves the frozen return and optionally locks the period.
     */
    public static function settle(int $tenantId, string $from, string $to, string $date, bool $lock): int
    {
        if (self::existingReturn($tenantId, $from, $to)) {
            throw new ValidationException('error.vat_already_settled');
        }
        $report = self::compute($tenantId, $from, $to);
        $rows = [];
        $sum = 0;
        foreach (self::vatAccountBalances($tenantId, $from, $to) as $b) {
            $bal = (int) $b['bal'];
            $sum += $bal;
            $rows[] = ['account' => (string) $b['account_number'], 'debit' => $bal > 0 ? Money::toDecimal($bal) : '', 'credit' => $bal < 0 ? Money::toDecimal(-$bal) : ''];
        }
        if (!$rows) {
            throw new ValidationException('error.vat_nothing_to_settle');
        }
        $toPay = $report['to_pay_ore'];
        $rows[] = ['account' => '2650', 'debit' => $toPay < 0 ? Money::toDecimal(-$toPay) : '', 'credit' => $toPay > 0 ? Money::toDecimal($toPay) : ''];
        $rounding = $sum - $toPay; // debit-side surplus goes to 3740 as credit
        if ($rounding !== 0) {
            $rows[] = ['account' => '3740', 'debit' => $rounding < 0 ? Money::toDecimal(-$rounding) : '', 'credit' => $rounding > 0 ? Money::toDecimal($rounding) : ''];
        }
        foreach (['2650' => 'Redovisningskonto för moms', '3740' => 'Öres- och kronutjämning'] as $n => $name) {
            AccountService::ensure($tenantId, (int) $n, $name);
        }
        return Db::transaction(function () use ($tenantId, $from, $to, $date, $rows, $report, $lock) {
            $vid = VoucherService::createPosted($tenantId, [
                'date' => $date,
                'series' => 'A',
                'description' => "Momsredovisning $from – $to",
                'rows' => $rows,
            ], 'vat_settlement');
            Db::insert('bookkeeping_vat_returns', [
                'tenant_id' => $tenantId,
                'period_start' => $from,
                'period_end' => $to,
                'boxes_json' => json_encode($report['boxes']),
                'settlement_voucher_id' => $vid,
                'created_by' => \App\Core\Auth::id(),
            ]);
            Audit::log($tenantId, 'vat_return', $vid, 'settled', null, ['from' => $from, 'to' => $to, 'boxes' => $report['boxes']]);
            if ($lock) {
                $year = FiscalYearService::forDate($tenantId, $to);
                if ($year && (!$year['locked_through'] || $year['locked_through'] < $to)) {
                    FiscalYearService::lockThrough($tenantId, (int) $year['id'], $to);
                }
            }
            return $vid;
        });
    }

    /**
     * Box number => element name in Skatteverket's eSKDUpload 6.0 DTD, in the DTD's element order
     * (the order is part of the DTD, so a file with the elements in another order is invalid).
     * Box 49 (MomsBetala) is signed: negative means VAT to be refunded. There is no separate refund element.
     */
    public const ESKD_ELEMENTS = [
        '05' => 'ForsMomsEjAnnan', '06' => 'UttagMoms', '07' => 'UlagMargbesk', '08' => 'HyrinkomstFriv',
        '20' => 'InkopVaruAnnatEg', '21' => 'InkopTjanstAnnatEg', '22' => 'InkopTjanstUtomEg',
        '23' => 'InkopVaruSverige', '24' => 'InkopTjanstSverige', '50' => 'MomsUlagImport',
        '35' => 'ForsVaruAnnatEg', '36' => 'ForsVaruUtomEg', '37' => 'InkopVaruMellan3p', '38' => 'ForsVaruMellan3p',
        '39' => 'ForsTjSkskAnnatEg', '40' => 'ForsTjOvrUtomEg', '41' => 'ForsKopareSkskSverige', '42' => 'ForsOvrigt',
        '10' => 'MomsUtgHog', '11' => 'MomsUtgMedel', '12' => 'MomsUtgLag',
        '30' => 'MomsInkopUtgHog', '31' => 'MomsInkopUtgMedel', '32' => 'MomsInkopUtgLag',
        '60' => 'MomsImportUtgHog', '61' => 'MomsImportUtgMedel', '62' => 'MomsImportUtgLag',
        '48' => 'MomsIngAvdr', '49' => 'MomsBetala',
    ];

    private const ESKD_DOCTYPE = '<!DOCTYPE eSKDUpload PUBLIC "-//Skatteverket, Sweden//DTD Skatteverket eSKDUpload-DTD Version 6.0//SV" '
        . '"https://www.skatteverket.se/download/18.3f4496fd14864cc5ac99cb1/1415022101213/eSKDUpload_6p0.dtd">';

    /**
     * The VAT return as a file for Skatteverket's e-service "Lämna momsdeklaration" (upload file, then sign there).
     * Period = YYYYMM of the period's last month (also for quarters and years). OrgNr = NNNNNN-NNNN.
     * Empty boxes are left out; box 49 is always written, also when it is 0.
     */
    public static function eskdXml(string $orgNr, string $periodEnd, array $boxes): string
    {
        $digits = preg_replace('/\D/', '', $orgNr);
        if (strlen($digits) === 12) {
            $digits = substr($digits, 2); // 16NNNNNNNNNN / 19YYMMDDNNNN -> 10 digits
        }
        if (strlen($digits) !== 10) {
            throw new ValidationException('error.vat_eskd_orgnr');
        }
        $lines = [
            '<?xml version="1.0" encoding="ISO-8859-1"?>',
            self::ESKD_DOCTYPE,
            '<eSKDUpload Version="6.0">',
            '  <OrgNr>' . substr($digits, 0, 6) . '-' . substr($digits, 6) . '</OrgNr>',
            '  <Moms>',
            '    <Period>' . (new \DateTimeImmutable($periodEnd))->format('Ym') . '</Period>',
        ];
        foreach (self::ESKD_ELEMENTS as $box => $element) {
            $box = sprintf('%02d', $box); // PHP turns keys like '49' into ints, so compare as text
            $amount = (int) ($boxes[$box] ?? $boxes[(int) $box] ?? 0);
            if ($amount !== 0 || $box === '49') {
                $lines[] = "    <$element>$amount</$element>";
            }
        }
        $lines[] = '  </Moms>';
        $lines[] = '</eSKDUpload>';
        // Only digits and ASCII tags, so the text is already valid ISO-8859-1.
        return implode("\r\n", $lines) . "\r\n";
    }

    public static function returns(int $tenantId): array
    {
        return Db::all('SELECT r.*, v.series, v.number FROM bookkeeping_vat_returns r LEFT JOIN bookkeeping_vouchers v ON v.id = r.settlement_voucher_id WHERE r.tenant_id = ? ORDER BY r.period_start DESC', [$tenantId]);
    }
}
