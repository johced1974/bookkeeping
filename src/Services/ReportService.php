<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

final class ReportService
{
    /** Income statement groups (BAS ranges), sign: +1 shows credit as positive. */
    public const INCOME_GROUPS = [
        ['key' => 'net_sales', 'from' => 3000, 'to' => 3799],
        ['key' => 'other_operating_income', 'from' => 3800, 'to' => 3999],
        ['key' => 'goods', 'from' => 4000, 'to' => 4999],
        ['key' => 'other_external', 'from' => 5000, 'to' => 6999],
        ['key' => 'personnel', 'from' => 7000, 'to' => 7699],
        ['key' => 'depreciation', 'from' => 7700, 'to' => 7899],
        ['key' => 'other_operating_expenses', 'from' => 7900, 'to' => 7999],
        ['key' => 'financial', 'from' => 8000, 'to' => 8799],
        ['key' => 'appropriations', 'from' => 8800, 'to' => 8899],
        ['key' => 'tax', 'from' => 8900, 'to' => 8989],
    ];

    public const BALANCE_GROUPS = [
        ['key' => 'fixed_assets', 'from' => 1000, 'to' => 1399, 'side' => 'assets'],
        ['key' => 'current_assets', 'from' => 1400, 'to' => 1999, 'side' => 'assets'],
        ['key' => 'equity', 'from' => 2000, 'to' => 2099, 'side' => 'liabilities'],
        ['key' => 'untaxed_reserves', 'from' => 2100, 'to' => 2199, 'side' => 'liabilities'],
        ['key' => 'provisions', 'from' => 2200, 'to' => 2299, 'side' => 'liabilities'],
        ['key' => 'long_term_liabilities', 'from' => 2300, 'to' => 2399, 'side' => 'liabilities'],
        ['key' => 'short_term_liabilities', 'from' => 2400, 'to' => 2999, 'side' => 'liabilities'],
    ];

    /** Net movement (debit - credit) per account for posted vouchers in a date range of a year. */
    public static function movements(int $tenantId, int $yearId, string $from, string $to): array
    {
        $m = [];
        foreach (Db::all(
            'SELECT r.account_number, SUM(r.debit_ore) AS d, SUM(r.credit_ore) AS c
             FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\' AND v.voucher_date BETWEEN ? AND ?
             GROUP BY r.account_number',
            [$tenantId, $yearId, $from, $to]
        ) as $r) {
            $m[(int) $r['account_number']] = ['d' => (int) $r['d'], 'c' => (int) $r['c']];
        }
        return $m;
    }

    /**
     * Trial balance (saldobalans) per account: opening (IB, incl. movements before $from),
     * period debit/credit and closing (UB).
     */
    public static function trialBalance(int $tenantId, array $year, string $from, string $to): array
    {
        $accounts = AccountService::map($tenantId);
        $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
        $opening = [];
        foreach ($ib as $acc => $amt) {
            $opening[$acc] = $amt;
        }
        if ($from > $year['start_date']) {
            $dayBefore = (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
            foreach (self::movements($tenantId, (int) $year['id'], $year['start_date'], $dayBefore) as $acc => $mv) {
                $opening[$acc] = ($opening[$acc] ?? 0) + $mv['d'] - $mv['c'];
            }
        }
        $period = self::movements($tenantId, (int) $year['id'], $from, $to);
        $nums = array_unique(array_merge(array_keys($opening), array_keys($period)));
        sort($nums);
        $rows = [];
        $tot = ['opening' => 0, 'debit' => 0, 'credit' => 0, 'closing' => 0];
        foreach ($nums as $n) {
            $o = $opening[$n] ?? 0;
            $d = $period[$n]['d'] ?? 0;
            $c = $period[$n]['c'] ?? 0;
            if ($o === 0 && $d === 0 && $c === 0) {
                continue;
            }
            $row = ['number' => $n, 'name' => isset($accounts[$n]) ? AccountService::name($accounts[$n]) : '?', 'opening' => $o, 'debit' => $d, 'credit' => $c, 'closing' => $o + $d - $c];
            $rows[] = $row;
            foreach ($tot as $k => $_) {
                $tot[$k] += $row[$k];
            }
        }
        return ['rows' => $rows, 'totals' => $tot];
    }

    /** General ledger (huvudbok): per account, its transactions with a running balance. */
    public static function generalLedger(int $tenantId, array $year, string $from, string $to, ?int $accFrom = null, ?int $accTo = null): array
    {
        $tb = self::trialBalance($tenantId, $year, $from, $to);
        $tx = Db::all(
            'SELECT r.account_number, r.description AS row_text, r.debit_ore, r.credit_ore, v.id AS voucher_id, v.series, v.number, v.voucher_date, v.description
             FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\' AND v.voucher_date BETWEEN ? AND ?
               AND (r.debit_ore <> 0 OR r.credit_ore <> 0)
             ORDER BY r.account_number, v.voucher_date, v.series, v.number, r.row_no',
            [$tenantId, $year['id'], $from, $to]
        );
        $byAcc = [];
        foreach ($tx as $t) {
            $byAcc[(int) $t['account_number']][] = $t;
        }
        $out = [];
        foreach ($tb['rows'] as $acc) {
            if (($accFrom && $acc['number'] < $accFrom) || ($accTo && $acc['number'] > $accTo)) {
                continue;
            }
            $bal = $acc['opening'];
            $lines = [];
            foreach ($byAcc[$acc['number']] ?? [] as $t) {
                $bal += (int) $t['debit_ore'] - (int) $t['credit_ore'];
                $lines[] = $t + ['balance' => $bal];
            }
            $out[] = $acc + ['lines' => $lines];
        }
        return $out;
    }

    /** Journal (grundbok): posted vouchers in registration order. */
    public static function journal(int $tenantId, int $yearId, string $from, string $to): array
    {
        $vs = Db::all(
            'SELECT * FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\' AND voucher_date BETWEEN ? AND ? ORDER BY series, number',
            [$tenantId, $yearId, $from, $to]
        );
        if (!$vs) {
            return [];
        }
        $ids = array_column($vs, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = [];
        foreach (Db::all("SELECT * FROM bookkeeping_voucher_rows WHERE voucher_id IN ($in) AND (debit_ore <> 0 OR credit_ore <> 0) ORDER BY voucher_id, row_no", $ids) as $r) {
            $rows[(int) $r['voucher_id']][] = $r;
        }
        foreach ($vs as &$v) {
            $v['rows'] = $rows[(int) $v['id']] ?? [];
        }
        return $vs;
    }

    /** Income statement: groups with accounts; amounts shown with income positive. */
    public static function incomeStatement(int $tenantId, array $year, string $from, string $to): array
    {
        $accounts = AccountService::map($tenantId);
        $mv = self::movements($tenantId, (int) $year['id'], $from, $to);
        $groups = [];
        $result = 0;
        foreach (self::INCOME_GROUPS as $g) {
            $lines = [];
            $sum = 0;
            foreach ($mv as $n => $m) {
                if ($n >= $g['from'] && $n <= $g['to']) {
                    $amt = $m['c'] - $m['d'];
                    if ($amt !== 0) {
                        $lines[] = ['number' => $n, 'name' => isset($accounts[$n]) ? AccountService::name($accounts[$n]) : '?', 'amount' => $amt];
                        $sum += $amt;
                    }
                }
            }
            usort($lines, fn ($a, $b) => $a['number'] <=> $b['number']);
            $groups[] = $g + ['lines' => $lines, 'sum' => $sum];
            $result += $sum;
        }
        return ['groups' => $groups, 'result' => $result];
    }

    /**
     * Put several statements (one per column, from incomeStatement() or balanceSheet())
     * side by side: every group gets the union of lines, with one amount per column.
     */
    public static function columns(array $reports): array
    {
        $out = [];
        foreach ($reports[0]['groups'] as $gi => $g) {
            $lines = [];
            foreach ($reports as $ci => $rep) {
                foreach ($rep['groups'][$gi]['lines'] as $l) {
                    $k = $l['number'] === null ? 'x' . $l['name'] : (string) $l['number'];
                    $lines[$k] ??= ['number' => $l['number'], 'name' => $l['name'], 'amounts' => array_fill(0, count($reports), 0)];
                    $lines[$k]['amounts'][$ci] = $l['amount'];
                }
            }
            uksort($lines, fn ($a, $b) => (str_starts_with((string) $a, 'x') <=> str_starts_with((string) $b, 'x')) ?: strnatcmp((string) $a, (string) $b));
            $g['lines'] = array_values($lines);
            $g['sums'] = array_map(fn ($rep) => $rep['groups'][$gi]['sum'], $reports);
            unset($g['sum']);
            $out[] = $g;
        }
        return [
            'groups' => $out,
            'result' => array_map(fn ($rep) => $rep['result'], $reports),
            'totals' => isset($reports[0]['totals']) ? array_map(fn ($rep) => $rep['totals'], $reports) : null,
            'gap' => array_map(fn ($rep) => $rep['gap'] ?? 0, $reports),
        ];
    }

    /** Balance sheet at $to. The year's not yet closed result is shown under equity. */
    public static function balanceSheet(int $tenantId, array $year, string $to): array
    {
        $tb = self::trialBalance($tenantId, $year, $year['start_date'], $to);
        $groups = [];
        $result = 0;
        foreach ($tb['rows'] as $r) {
            if ($r['number'] >= 3000) {
                $result -= $r['closing'];
            }
        }
        $totals = ['assets' => 0, 'liabilities' => 0];
        foreach (self::BALANCE_GROUPS as $g) {
            $lines = [];
            $sum = 0;
            foreach ($tb['rows'] as $r) {
                if ($r['number'] >= $g['from'] && $r['number'] <= $g['to'] && $r['closing'] !== 0) {
                    $amt = $g['side'] === 'assets' ? $r['closing'] : -$r['closing'];
                    $lines[] = ['number' => $r['number'], 'name' => $r['name'], 'amount' => $amt];
                    $sum += $amt;
                }
            }
            if ($g['key'] === 'equity' && $result !== 0) {
                $lines[] = ['number' => null, 'name' => t('report.unclosed_result'), 'amount' => $result];
                $sum += $result;
            }
            $groups[] = $g + ['lines' => $lines, 'sum' => $sum];
            $totals[$g['side']] += $sum;
        }
        // Opening balances that do not add up to zero (e.g. an earlier year's result never booked
        // to equity in the old system) are shown as their own equity line, like Fortnox does.
        $gap = $totals['assets'] - $totals['liabilities'];
        if ($gap !== 0) {
            foreach ($groups as &$g) {
                if ($g['key'] === 'equity') {
                    $g['lines'][] = ['number' => null, 'name' => t('report.unbooked_prior'), 'amount' => $gap];
                    $g['sum'] += $gap;
                }
            }
            unset($g);
            $totals['liabilities'] += $gap;
        }
        return ['groups' => $groups, 'totals' => $totals, 'result' => $result, 'gap' => $gap];
    }
}
