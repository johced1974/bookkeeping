<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;

/**
 * Year verification before bokslut: does the year balance, does the opening balance match last year's
 * closing balance, is anything left undone? Each check: key, level (ok|info|warn|error), params, rows, fix.
 */
final class YearCheckService
{
    public static function run(int $tenantId, array $year): array
    {
        $yid = (int) $year['id'];
        $checks = [];
        $add = function (string $key, string $level, array $params = [], array $rows = [], ?string $fix = null) use (&$checks) {
            $checks[] = compact('key', 'level', 'params', 'rows', 'fix');
        };
        $ib = FiscalYearService::openingBalances($tenantId, $yid);
        $ub = FiscalYearService::closingBalances($tenantId, $yid);
        $names = AccountService::map($tenantId);
        $name = fn (int $n) => isset($names[$n]) ? AccountService::name($names[$n]) : '';

        // 1. Drafts
        $drafts = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'draft\'', [$tenantId, $yid]);
        $add('drafts', $drafts ? 'warn' : 'ok', ['count' => $drafts]);

        // 2. Every posted voucher balances
        $bad = Db::all(
            'SELECT v.id, v.series, v.number, v.voucher_date, SUM(r.debit_ore) AS d, SUM(r.credit_ore) AS c
             FROM bookkeeping_vouchers v JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\'
             GROUP BY v.id HAVING SUM(r.debit_ore) <> SUM(r.credit_ore)',
            [$tenantId, $yid]
        );
        $add('vouchers_balance', $bad ? 'error' : 'ok', ['count' => count($bad)], array_map(fn ($v) => [
            'label' => $v['series'] . $v['number'] . ' ' . $v['voucher_date'], 'amount' => (int) $v['d'] - (int) $v['c'], 'voucher_id' => (int) $v['id'],
        ], $bad));

        // 3. Vouchers dated outside the year
        $outside = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND (voucher_date < ? OR voucher_date > ?)', [$tenantId, $yid, $year['start_date'], $year['end_date']]);
        if ($outside) {
            $add('dates_outside', 'error', ['count' => $outside]);
        }

        // 4. Opening balances sum to zero, and contain only balance accounts
        $ibSum = array_sum($ib);
        $resultInIb = array_filter($ib, fn ($amt, $acc) => !AccountService::isBalanceAccount($acc), ARRAY_FILTER_USE_BOTH);
        if ($resultInIb) {
            $add('ib_result_accounts', 'error', [], self::rows($resultInIb, $name));
        }
        if ($ibSum !== 0) {
            $add('ib_unbalanced', 'error', ['diff' => money($ibSum), 'fix_amount' => money(-$ibSum)], [], 'ib_gap');
        } else {
            $add('ib_balanced', 'ok');
        }

        // 5. Opening balances = previous year's closing balances
        $prev = FiscalYearService::previous($tenantId, $year);
        if ($prev) {
            $prevUb = FiscalYearService::closingBalances($tenantId, (int) $prev['id']);
            $diffs = [];
            foreach (array_unique(array_merge(array_keys($prevUb), array_keys($ib))) as $acc) {
                $d = ($ib[$acc] ?? 0) - ($prevUb[$acc] ?? 0);
                if ($d !== 0) {
                    $diffs[$acc] = ['label' => $acc . ' ' . $name($acc), 'amount' => $d, 'ib' => $ib[$acc] ?? 0, 'ub' => $prevUb[$acc] ?? 0];
                }
            }
            ksort($diffs);
            $add('ib_vs_prev_ub', $diffs ? 'error' : 'ok', ['year' => self::label($prev), 'count' => count($diffs)], array_values($diffs), $diffs && $year['status'] !== 'closed' ? 'carry_over' : null);
        } else {
            $cmp = ClosingService::previousFromArchive($tenantId, $year);
            if ($cmp) {
                $rows = self::compareWithArchive($tenantId, $year, $ib, $cmp['values']);
                $empty = !array_filter($ib);
                $add('ib_vs_archive', $rows ? 'error' : 'ok', ['source' => $cmp['source'], 'label' => $cmp['label'], 'count' => count($rows), 'empty' => $empty], $rows, $rows && $year['status'] !== 'closed' ? 'ib_from_archive' : null);
            } else {
                $add('no_previous', 'info');
            }
        }

        // 6. Previous year's result still on 2099 (not yet disposed after the årsstämma)
        $mv = ReportService::movements($tenantId, $yid, $year['start_date'], $year['end_date']);
        if (($ib[2099] ?? 0) !== 0 && (($mv[2099]['d'] ?? 0) === 0 && ($mv[2099]['c'] ?? 0) === 0)) {
            $add('prev_result_undisposed', 'warn', ['amount' => money(-$ib[2099])], [], 'dispose_result');
        }

        // 7. Gaps in voucher numbering per series
        $gaps = [];
        foreach (Db::all('SELECT series, MIN(number) AS lo, MAX(number) AS hi, COUNT(*) AS n FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\' GROUP BY series', [$tenantId, $yid]) as $s) {
            $missing = (int) $s['hi'] - (int) $s['lo'] + 1 - (int) $s['n'];
            if ($missing > 0 || (int) $s['lo'] > 1) {
                $gaps[] = ['label' => t('check.series', ['series' => $s['series']]), 'amount' => null, 'text' => $s['lo'] . '–' . $s['hi'] . ', ' . $s['n'] . ' st'];
            }
        }
        $add('number_gaps', $gaps ? 'warn' : 'ok', [], $gaps);

        // 8. VAT not settled at year end (2610–2649 should be moved to 2650 by the last momsredovisning)
        $vat = array_filter($ub, fn ($amt, $acc) => $acc >= 2610 && $acc <= 2649, ARRAY_FILTER_USE_BOTH);
        $add('vat_settled', $vat ? 'warn' : 'ok', [], self::rows($vat, $name));

        // 9. Odd signs: negative cash, credit receivables, debit payables
        $odd = [];
        foreach ($ub as $acc => $amt) {
            if (($acc >= 1900 && $acc <= 1979 && $amt < 0) || ($acc >= 1510 && $acc <= 1519 && $amt < 0) || ($acc >= 2440 && $acc <= 2449 && $amt > 0)) {
                $odd[$acc] = $amt;
            }
        }
        $add('odd_signs', $odd ? 'warn' : 'ok', [], self::rows($odd, $name));

        // 10. Balance sheet balances at year end
        $bs = ReportService::balanceSheet($tenantId, $year, $year['end_date']);
        $add('balance_sheet', $bs['gap'] !== 0 ? 'error' : 'ok', ['diff' => money($bs['gap']), 'assets' => money($bs['totals']['assets'])]);

        // 11. Accounts without an INK2 mapping
        $unmapped = Ink2Service::fromBooks($tenantId, $year)['unmapped'];
        if ($unmapped) {
            $add('unmapped', 'warn', [], self::rows($unmapped, $name));
        }

        // 12. Income tax booked (aktiebolag with a profit)
        $tenant = Db::one('SELECT legal_form FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        if (($tenant['legal_form'] ?? 'AB') === 'AB') {
            $taxBooked = false;
            foreach ($mv as $acc => $m) {
                $taxBooked = $taxBooked || ($acc >= 8900 && $acc <= 8989 && $m['d'] !== $m['c']);
            }
            $result = 0;
            foreach ($mv as $acc => $m) {
                if ($acc >= 3000 && $acc < 8990) {
                    $result += $m['c'] - $m['d'];
                }
            }
            $add('tax_booked', $taxBooked || $result <= 0 ? 'ok' : 'info', ['result' => money($result)]);
        }

        $levels = array_count_values(array_column($checks, 'level'));
        return ['checks' => $checks, 'errors' => $levels['error'] ?? 0, 'warnings' => $levels['warn'] ?? 0];
    }

    /** Compare this year's IB grouped by INK2R code with the previous year's INK2R from an uploaded bokslut (kronor). */
    private static function compareWithArchive(int $tenantId, array $year, array $ib, array $prevValues): array
    {
        $def = Ink2Service::def();
        $sru = array_column(Db::all('SELECT number, sru_code FROM bookkeeping_accounts WHERE tenant_id = ?', [$tenantId]), 'sru_code', 'number');
        $grouped = [];
        foreach ($ib as $acc => $amt) {
            $code = Ink2Service::codeFor($acc, $sru[$acc] ?? null);
            if ($code === null || !in_array($def['fields'][$code][3], ['asset', 'liab'], true)) {
                continue;
            }
            $grouped[$code] = ($grouped[$code] ?? 0) + ($def['fields'][$code][3] === 'asset' ? $amt : -$amt);
        }
        $rows = [];
        foreach ($def['fields'] as $code => $f) {
            if (!in_array($f[3], ['asset', 'liab'], true)) {
                continue;
            }
            $now = (int) round(($grouped[$code] ?? 0) / 100);
            $before = (int) ($prevValues[$code] ?? 0);
            if (abs($now - $before) > 1) { // whole kronor, allow rounding
                $rows[] = ['label' => $f[0] . ' ' . $f[1], 'amount' => ($now - $before) * 100, 'ib' => $now * 100, 'ub' => $before * 100];
            }
        }
        return $rows;
    }

    private static function rows(array $amounts, callable $name): array
    {
        ksort($amounts);
        $out = [];
        foreach ($amounts as $acc => $amt) {
            $out[] = ['label' => $acc . ' ' . $name($acc), 'amount' => $amt];
        }
        return $out;
    }

    public static function label(array $year): string
    {
        return substr($year['start_date'], 5) === '01-01' && substr($year['end_date'], 5) === '12-31'
            ? substr($year['start_date'], 0, 4)
            : $year['start_date'] . ' – ' . $year['end_date'];
    }

    /**
     * Fix: opening balances that do not sum to zero. The difference is put on an equity account
     * (2099 by default: an earlier year's result that was never booked to equity), so the year balances.
     */
    public static function fixIbGap(int $tenantId, array $year, int $account = 2099): int
    {
        if (!in_array($account, [2091, 2098, 2099], true)) {
            throw new ValidationException('error.invalid_account');
        }
        FiscalYearService::assertWritable($year, $year['start_date']);
        $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
        $gap = array_sum($ib);
        if ($gap === 0) {
            return 0;
        }
        AccountService::ensure($tenantId, $account, (string) $account);
        $ib[$account] = ($ib[$account] ?? 0) - $gap;
        FiscalYearService::setOpeningBalances($tenantId, (int) $year['id'], $ib);
        Audit::log($tenantId, 'fiscal_year', (int) $year['id'], 'ib_gap_fixed', null, ['account' => $account, 'amount' => -$gap]);
        return -$gap;
    }
}
