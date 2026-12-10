<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Money;

/**
 * Deterministic health checks of one company's books for one fiscal year. Used by the AI
 * assistant (tools check_books and compare_opening_balances) so its analysis rests on exact
 * figures instead of the model adding up numbers. Amounts are in öre, debit positive.
 */
final class BooksCheckService
{
    /**
     * Compare a year's opening balances (IB) with the previous year's closing balances (UB).
     * The previous year's UB includes its not yet closed result on 2099, like a carry-over.
     */
    public static function openingVsPreviousClosing(int $tenantId, array $year): array
    {
        $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
        $prev = FiscalYearService::previous($tenantId, $year);
        $out = [
            'year' => $year['start_date'] . ' – ' . $year['end_date'],
            'opening_sum' => array_sum($ib),
            'opening_count' => count(array_filter($ib)),
            'previous_year' => null,
            'differences' => [],
        ];
        if (!$prev) {
            return $out;
        }
        $ub = FiscalYearService::closingBalances($tenantId, (int) $prev['id']);
        $prevHasData = $ub || (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\'', [$tenantId, $prev['id']]) > 0;
        $out['previous_year'] = $prev['start_date'] . ' – ' . $prev['end_date'];
        $out['previous_year_has_data'] = $prevHasData;
        $out['previous_unclosed_result'] = self::unclosedResult($tenantId, (int) $prev['id']);
        if (!$prevHasData) {
            return $out;
        }
        $accounts = AccountService::map($tenantId);
        $nums = array_unique(array_merge(array_keys($ib), array_keys($ub)));
        sort($nums);
        foreach ($nums as $n) {
            $a = $ib[$n] ?? 0;
            $b = $ub[$n] ?? 0;
            if ($a !== $b) {
                $out['differences'][] = ['account' => $n, 'name' => isset($accounts[$n]) ? AccountService::name($accounts[$n]) : '?', 'opening' => $a, 'previous_closing' => $b, 'difference' => $a - $b];
            }
        }
        return $out;
    }

    /** Result (classes 3–8) of a year's posted vouchers, as an equity amount (credit negative = profit). */
    public static function unclosedResult(int $tenantId, int $yearId): int
    {
        return (int) Db::value(
            'SELECT COALESCE(SUM(r.debit_ore - r.credit_ore), 0) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\' AND r.account_number >= 3000',
            [$tenantId, $yearId]
        );
    }

    /**
     * Run all checks for a year. Each finding: code, severity (error|warning|info), message (English,
     * for the assistant) and data. An empty list means nothing odd was found.
     */
    public static function check(int $tenantId, array $year): array
    {
        $f = [];
        $yid = (int) $year['id'];
        $kr = fn (int $ore) => Money::format($ore) . ' kr';

        // 1. Opening balances must add up to zero.
        $cmp = self::openingVsPreviousClosing($tenantId, $year);
        if ($cmp['opening_sum'] !== 0) {
            $sum = $cmp['opening_sum'];
            $f[] = ['code' => 'opening_unbalanced', 'severity' => 'error',
                'message' => 'The opening balances (IB) do not add up to zero: debit exceeds credit by ' . $kr($sum) . ' (negative = credit exceeds debit). '
                    . 'The balance sheet shows this as "Ej överfört resultat tidigare år". Usual cause: the previous year was never closed in the old system, '
                    . 'so its result was never moved to equity (2099 Årets resultat, later 2098 after the AGM decision). Typical fix: change the IB of 2099 '
                    . '(or 2098) by ' . $kr(-$sum) . ' so the IB balances, after checking the amount against last year\'s annual report or result.',
                'data' => ['sum' => Money::toDecimal($sum), 'fix_delta_on_equity' => Money::toDecimal(-$sum), 'ib_2099' => Money::toDecimal(FiscalYearService::openingBalances($tenantId, $yid)[2099] ?? 0)]];
        }

        // 2. IB must match the previous year's UB when that year is in the system.
        if ($cmp['differences']) {
            $f[] = ['code' => 'opening_differs_from_previous_closing', 'severity' => 'error',
                'message' => count($cmp['differences']) . ' account(s) have an IB that differs from the UB of ' . $cmp['previous_year']
                    . '. Usually the previous year was changed after the carry-over, or the IB was typed or imported by hand. '
                    . 'Fix: carry over again on the year\'s opening balance page (/years), or change only the differing accounts.',
                'data' => ['previous_year' => $cmp['previous_year'], 'differences' => array_map(fn ($d) => ['account' => $d['account'], 'name' => $d['name'],
                    'opening' => Money::toDecimal($d['opening']), 'previous_closing' => Money::toDecimal($d['previous_closing']), 'difference' => Money::toDecimal($d['difference'])], array_slice($cmp['differences'], 0, 60))]];
        } elseif ($cmp['previous_year'] && empty($cmp['previous_year_has_data']) && $cmp['opening_count'] > 0) {
            $f[] = ['code' => 'previous_year_empty', 'severity' => 'info',
                'message' => 'The previous year ' . $cmp['previous_year'] . ' exists but has no verifikat, so its UB cannot be compared with this year\'s IB.', 'data' => []];
        }

        // 3. Previous result still on 2099 with no disposition booked this year.
        $ib2099 = FiscalYearService::openingBalances($tenantId, $yid)[2099] ?? 0;
        if ($ib2099 !== 0) {
            $moved = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\' AND r.account_number = 2099', [$tenantId, $yid]);
            if (!$moved) {
                $f[] = ['code' => 'result_not_disposed', 'severity' => 'info',
                    'message' => 'Last year\'s result (' . $kr(-$ib2099) . ' as equity; negative = loss) is still on 2099 in the IB and no verifikat this year moves it. '
                        . 'After the AGM (AB) it is normally moved 2099 → 2098 (or to 2091 Balanserad vinst), and any dividend booked to 2898.',
                    'data' => ['ib_2099' => Money::toDecimal($ib2099)]];
            }
        }

        // 4. Posted verifikat that do not balance (should never happen; data imported or edited outside the app).
        $unb = Db::all(
            'SELECT v.id, v.series, v.number, v.voucher_date, SUM(r.debit_ore) - SUM(r.credit_ore) AS diff FROM bookkeeping_vouchers v JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\' GROUP BY v.id HAVING diff <> 0 LIMIT 20',
            [$tenantId, $yid]
        );
        if ($unb) {
            $f[] = ['code' => 'unbalanced_vouchers', 'severity' => 'error', 'message' => count($unb) . ' posted verifikat do not balance.',
                'data' => array_map(fn ($v) => ['id' => (int) $v['id'], 'label' => $v['series'] . $v['number'], 'date' => $v['voucher_date'], 'difference' => Money::toDecimal((int) $v['diff'])], $unb)];
        }

        // 5. Gaps in the numbering of a series.
        $gaps = [];
        foreach (Db::all('SELECT series, MIN(number) AS lo, MAX(number) AS hi, COUNT(*) AS n FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\' AND number IS NOT NULL GROUP BY series', [$tenantId, $yid]) as $s) {
            $missing = (int) $s['hi'] - (int) $s['lo'] + 1 - (int) $s['n'];
            if ($missing > 0 || (int) $s['lo'] > 1) {
                $have = array_map('intval', array_column(Db::all('SELECT number FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\' AND series = ?', [$tenantId, $yid, $s['series']]), 'number'));
                $nums = array_slice(array_values(array_diff(range(1, (int) $s['hi']), $have)), 0, 30);
                $gaps[] = ['series' => $s['series'], 'missing' => $nums];
            }
        }
        if ($gaps) {
            $f[] = ['code' => 'numbering_gaps', 'severity' => 'warning', 'message' => 'Verifikat numbers are missing in a series (BFL requires an unbroken sequence; imported data can explain it).', 'data' => $gaps];
        }

        // 6. Drafts that are not in the reports.
        $drafts = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'draft\'', [$tenantId, $yid]);
        if ($drafts) {
            $f[] = ['code' => 'drafts', 'severity' => 'info', 'message' => $drafts . ' draft(s) in this year are not posted and do not count in reports.', 'data' => ['count' => $drafts]];
        }

        // 7. Balance accounts with an unusual sign at year end (or today).
        $to = min($year['end_date'], max($year['start_date'], date('Y-m-d')));
        $tb = ReportService::trialBalance($tenantId, $year, $year['start_date'], $to);
        $odd = [];
        foreach ($tb['rows'] as $r) {
            $n = $r['number'];
            $c = $r['closing'];
            $rule = match (true) {
                $n >= 1900 && $n <= 1979 && $c < -100 => 'cash/bank account in credit (negative)',
                $n >= 1500 && $n <= 1519 && $c < -100 => 'customer receivables in credit (customer paid more than invoiced, or payment booked without invoice)',
                $n >= 2440 && $n <= 2449 && $c > 100 => 'supplier payables in debit (paid more than invoiced, or invoice not booked)',
                $n >= 2610 && $n <= 2639 && $c > 100 => 'output VAT account in debit',
                $n >= 2640 && $n <= 2649 && $c < -100 => 'input VAT account in credit',
                default => null,
            };
            if ($rule) {
                $odd[] = ['account' => $n, 'name' => $r['name'], 'balance' => Money::toDecimal($c), 'why' => $rule];
            }
        }
        if ($odd) {
            $f[] = ['code' => 'unusual_balances', 'severity' => 'warning', 'message' => 'Some balance accounts have an unusual sign on ' . $to . '.', 'data' => $odd];
        }

        // 8. VAT accounts not settled to 2650 for VAT periods that have ended.
        $vatLeft = 0;
        foreach ($tb['rows'] as $r) {
            if ($r['number'] >= 2610 && $r['number'] <= 2649) {
                $vatLeft += $r['closing'];
            }
        }
        if ($year['end_date'] < date('Y-m-d') && $vatLeft !== 0) {
            $f[] = ['code' => 'vat_not_settled', 'severity' => 'warning',
                'message' => 'The year has ended but 2610–2649 still hold ' . $kr($vatLeft) . ' net. Normally the last VAT period is settled to 2650 (Redovisningskonto för moms).',
                'data' => ['net' => Money::toDecimal($vatLeft)]];
        }

        return $f;
    }
}
