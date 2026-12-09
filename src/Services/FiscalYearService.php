<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;

final class FiscalYearService
{
    public static function all(int $tenantId): array
    {
        return Db::all('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? ORDER BY start_date DESC', [$tenantId]);
    }

    public static function find(int $tenantId, int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
    }

    public static function forDate(int $tenantId, string $date): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? AND ? BETWEEN start_date AND end_date', [$tenantId, $date]);
    }

    public static function previous(int $tenantId, array $year): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? AND end_date = DATE_SUB(?, INTERVAL 1 DAY)', [$tenantId, $year['start_date']]);
    }

    /** The default year for a tenant: the one containing today, else the latest. */
    public static function current(int $tenantId): ?array
    {
        return self::forDate($tenantId, date('Y-m-d'))
            ?? Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? ORDER BY start_date DESC LIMIT 1', [$tenantId]);
    }

    /**
     * Create a fiscal year. A year is normally 12 months; BFL allows a first or changed
     * year to be shorter or up to 18 months. Opening balances carry over from the previous year.
     */
    public static function create(int $tenantId, string $start, string $end): int
    {
        $s = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $e = \DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        if (!$s || !$e || $s->format('Y-m-d') !== $start || $e->format('Y-m-d') !== $end || $e <= $s) {
            throw new ValidationException('error.year_dates');
        }
        if ((int) $s->format('d') !== 1 || $e->modify('+1 day')->format('d') !== '01') {
            throw new ValidationException('error.year_whole_months');
        }
        if ($s->modify('+18 months') <= $e) {
            throw new ValidationException('error.year_too_long');
        }
        $overlap = Db::value('SELECT COUNT(*) FROM bookkeeping_fiscal_years WHERE tenant_id = ? AND start_date <= ? AND end_date >= ?', [$tenantId, $end, $start]);
        if ($overlap) {
            throw new ValidationException('error.year_overlap');
        }
        return Db::transaction(function () use ($tenantId, $start, $end) {
            $id = Db::insert('bookkeeping_fiscal_years', ['tenant_id' => $tenantId, 'start_date' => $start, 'end_date' => $end]);
            Audit::log($tenantId, 'fiscal_year', $id, 'created', null, ['start' => $start, 'end' => $end]);
            $year = self::find($tenantId, $id);
            if (self::previous($tenantId, $year)) {
                self::carryOver($tenantId, $id);
            }
            return $id;
        });
    }

    /** Next year directly after the latest one (12 months). */
    public static function createNext(int $tenantId): int
    {
        $last = Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? ORDER BY end_date DESC LIMIT 1', [$tenantId]);
        if (!$last) {
            throw new ValidationException('error.no_year');
        }
        $start = (new \DateTimeImmutable($last['end_date']))->modify('+1 day');
        return self::create($tenantId, $start->format('Y-m-d'), $start->modify('+12 months -1 day')->format('Y-m-d'));
    }

    /**
     * Closing balances (utgående balans) of balance accounts for a year, in öre.
     * The year's unclosed result (classes 3-8) is added to 2099 so the balance sheet balances.
     */
    public static function closingBalances(int $tenantId, int $yearId): array
    {
        $ub = [];
        foreach (Db::all('SELECT account_number, amount_ore FROM bookkeeping_opening_balances WHERE fiscal_year_id = ? AND tenant_id = ?', [$yearId, $tenantId]) as $r) {
            $ub[(int) $r['account_number']] = (int) $r['amount_ore'];
        }
        $result = 0;
        $rows = Db::all(
            'SELECT r.account_number, SUM(r.debit_ore - r.credit_ore) AS net
             FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = \'posted\'
             GROUP BY r.account_number',
            [$tenantId, $yearId]
        );
        foreach ($rows as $r) {
            $n = (int) $r['account_number'];
            if (AccountService::isBalanceAccount($n)) {
                $ub[$n] = ($ub[$n] ?? 0) + (int) $r['net'];
            } else {
                $result += (int) $r['net'];
            }
        }
        if ($result !== 0) {
            $ub[2099] = ($ub[2099] ?? 0) + $result;
        }
        return array_filter($ub, fn ($v) => $v !== 0);
    }

    /** Set opening balances of a year from the previous year's closing balances. */
    public static function carryOver(int $tenantId, int $yearId): int
    {
        $year = self::find($tenantId, $yearId);
        $prev = $year ? self::previous($tenantId, $year) : null;
        if (!$prev) {
            throw new ValidationException('error.no_previous_year');
        }
        $ub = self::closingBalances($tenantId, (int) $prev['id']);
        Db::transaction(function () use ($tenantId, $yearId, $ub) {
            Db::run('DELETE FROM bookkeeping_opening_balances WHERE fiscal_year_id = ? AND tenant_id = ?', [$yearId, $tenantId]);
            foreach ($ub as $acc => $amt) {
                AccountService::ensure($tenantId, $acc, (string) $acc);
                Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $yearId, 'tenant_id' => $tenantId, 'account_number' => $acc, 'amount_ore' => $amt]);
            }
            Audit::log($tenantId, 'fiscal_year', $yearId, 'opening_balances_carried_over', null, $ub);
        });
        return count($ub);
    }

    /** Manually set opening balances (e.g. first year in the system). Must balance to zero. */
    public static function setOpeningBalances(int $tenantId, int $yearId, array $balances): void
    {
        $year = self::find($tenantId, $yearId);
        if (!$year) {
            throw new ValidationException('error.no_year');
        }
        self::assertWritable($year, $year['start_date']);
        $sum = 0;
        foreach ($balances as $acc => $amt) {
            if (!AccountService::isBalanceAccount((int) $acc)) {
                throw new ValidationException('error.ib_balance_accounts_only');
            }
            $sum += $amt;
        }
        if ($sum !== 0) {
            throw new ValidationException('error.ib_unbalanced', ['diff' => money($sum)]);
        }
        Db::transaction(function () use ($tenantId, $yearId, $balances) {
            $before = Db::all('SELECT account_number, amount_ore FROM bookkeeping_opening_balances WHERE fiscal_year_id = ?', [$yearId]);
            Db::run('DELETE FROM bookkeeping_opening_balances WHERE fiscal_year_id = ? AND tenant_id = ?', [$yearId, $tenantId]);
            foreach ($balances as $acc => $amt) {
                if ($amt !== 0) {
                    Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $yearId, 'tenant_id' => $tenantId, 'account_number' => (int) $acc, 'amount_ore' => $amt]);
                }
            }
            Audit::log($tenantId, 'fiscal_year', $yearId, 'opening_balances_set', $before, $balances);
        });
    }

    public static function openingBalances(int $tenantId, int $yearId): array
    {
        $r = [];
        foreach (Db::all('SELECT account_number, amount_ore FROM bookkeeping_opening_balances WHERE fiscal_year_id = ? AND tenant_id = ? ORDER BY account_number', [$yearId, $tenantId]) as $row) {
            $r[(int) $row['account_number']] = (int) $row['amount_ore'];
        }
        return $r;
    }

    /** Lock all dates up to and including $through (period lock). Locks can only move forward. */
    public static function lockThrough(int $tenantId, int $yearId, string $through): void
    {
        $year = self::find($tenantId, $yearId);
        if (!$year || $through < $year['start_date'] || $through > $year['end_date']) {
            throw new ValidationException('error.lock_date');
        }
        if ($year['locked_through'] && $through < $year['locked_through']) {
            throw new ValidationException('error.lock_backwards');
        }
        $drafts = Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'draft\' AND voucher_date <= ?', [$tenantId, $yearId, $through]);
        if ($drafts) {
            throw new ValidationException('error.lock_drafts', ['count' => $drafts]);
        }
        Db::update('bookkeeping_fiscal_years', ['locked_through' => $through], ['id' => $yearId, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'fiscal_year', $yearId, 'locked', ['locked_through' => $year['locked_through']], ['locked_through' => $through]);
    }

    public static function close(int $tenantId, int $yearId): void
    {
        $year = self::find($tenantId, $yearId);
        if (!$year) {
            throw new ValidationException('error.no_year');
        }
        $drafts = Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'draft\'', [$tenantId, $yearId]);
        if ($drafts) {
            throw new ValidationException('error.lock_drafts', ['count' => $drafts]);
        }
        Db::update('bookkeeping_fiscal_years', ['status' => 'closed', 'locked_through' => $year['end_date']], ['id' => $yearId, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'fiscal_year', $yearId, 'closed');
    }

    public static function isLocked(array $year, string $date): bool
    {
        return $year['status'] === 'closed' || ($year['locked_through'] !== null && $date <= $year['locked_through']);
    }

    public static function assertWritable(array $year, string $date): void
    {
        if (self::isLocked($year, $date)) {
            throw new ValidationException('error.period_locked', ['date' => $date]);
        }
    }

    /** VAT periods (start, end) for a year according to the tenant's VAT period setting. */
    public static function vatPeriods(array $year, string $vatPeriod): array
    {
        $months = ['month' => 1, 'quarter' => 3, 'year' => 12][$vatPeriod] ?? 3;
        $periods = [];
        $start = new \DateTimeImmutable($year['start_date']);
        $yearEnd = new \DateTimeImmutable($year['end_date']);
        if ($months === 12) {
            return [[$year['start_date'], $year['end_date']]];
        }
        // Quarterly periods follow calendar quarters.
        $cur = $start;
        while ($cur <= $yearEnd) {
            $m = (int) $cur->format('n');
            $len = $months === 3 ? (3 - (($m - 1) % 3)) : 1;
            $end = $cur->modify("+{$len} months -1 day");
            if ($end > $yearEnd) {
                $end = $yearEnd;
            }
            $periods[] = [$cur->format('Y-m-d'), $end->format('Y-m-d')];
            $cur = $end->modify('+1 day');
        }
        return $periods;
    }
}
