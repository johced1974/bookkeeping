<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Filing deadlines for a company: VAT returns, employer returns (arbetsgivardeklaration),
 * income tax return with year-end closing (INK2) and the annual report to Bolagsverket.
 *
 * Pure date logic, no database: the reminder job and the dashboard pass in what they know.
 * Dates follow Skatteverket's rules for e-filing by a company with turnover up to 40 MSEK,
 * moved to the next working day when they fall on a weekend or public holiday.
 */
final class DeadlineService
{
    public const KINDS = ['vat', 'agi', 'ink2', 'annual_report'];

    /**
     * VAT return due date for a period ending $periodEnd.
     * Month/quarter: the 12th of the second month after, except August (17th, the summer exception).
     * Year: the 26th of the second month after the fiscal year (e-filing, no EU trade).
     */
    public static function vatDue(string $periodEnd, string $vatPeriod): string
    {
        $m = (new \DateTimeImmutable($periodEnd))->modify('first day of +2 months');
        if ($vatPeriod === 'year') {
            return self::workday($m->format('Y-m') . '-26');
        }
        return self::workday($m->format('Y-m') . ($m->format('n') === '8' ? '-17' : '-12'));
    }

    /** Employer return for salaries paid in $month (YYYY-MM): the 12th of the next month, 17th in January and August. */
    public static function agiDue(string $month): string
    {
        $m = (new \DateTimeImmutable($month . '-01'))->modify('+1 month');
        return self::workday($m->format('Y-m') . (in_array($m->format('n'), ['1', '8'], true) ? '-17' : '-12'));
    }

    /**
     * INK2 (aktiebolag), filed digitally, by when the fiscal year ends:
     * Jan–Apr: 15 Dec the same year; May–Jun: 15 Jan; Jul–Aug: 1 Apr; Sep–Dec: 1 Aug the year after.
     */
    public static function ink2Due(string $yearEnd): string
    {
        $d = new \DateTimeImmutable($yearEnd);
        $y = (int) $d->format('Y');
        $m = (int) $d->format('n');
        $due = match (true) {
            $m <= 4 => "$y-12-15",
            $m <= 6 => ($y + 1) . '-01-15',
            $m <= 8 => ($y + 1) . '-04-01',
            default => ($y + 1) . '-08-01',
        };
        return self::workday($due);
    }

    /** Annual report: must have reached Bolagsverket within 7 months of the fiscal year end. No moving to a workday. */
    public static function annualReportDue(string $yearEnd): string
    {
        return (new \DateTimeImmutable($yearEnd))->modify('first day of +7 months')->modify('last day of this month')->format('Y-m-d');
    }

    /**
     * Deadlines that matter around $today: from $daysBack ago to $daysAhead ahead.
     * @param array $tenant  needs vat_registered, vat_period, legal_form
     * @param array $years   fiscal years: start_date, end_date
     * @param array $enabled kind => bool (missing = on)
     * @return list<array{kind:string, ref:string, due:string, period_start:string, period_end:string}>
     */
    public static function upcoming(array $tenant, array $years, string $today, array $enabled = [], int $daysBack = 60, int $daysAhead = 45): array
    {
        $from = (new \DateTimeImmutable($today))->modify("-$daysBack days")->format('Y-m-d');
        $to = (new \DateTimeImmutable($today))->modify("+$daysAhead days")->format('Y-m-d');
        $on = fn (string $k) => $enabled[$k] ?? true;
        $out = [];
        $add = function (string $kind, string $ref, string $due, string $ps, string $pe) use (&$out, $from, $to) {
            if ($due >= $from && $due <= $to) {
                $out[] = ['kind' => $kind, 'ref' => $ref, 'due' => $due, 'period_start' => $ps, 'period_end' => $pe];
            }
        };
        $isAb = ($tenant['legal_form'] ?? 'AB') === 'AB';

        foreach ($years as $y) {
            if ($on('vat') && !empty($tenant['vat_registered'])) {
                foreach (FiscalYearService::vatPeriods($y, (string) $tenant['vat_period']) as [$ps, $pe]) {
                    $add('vat', "vat:$ps:$pe", self::vatDue($pe, (string) $tenant['vat_period']), $ps, $pe);
                }
            }
            if ($isAb && $on('ink2')) {
                $add('ink2', "ink2:{$y['end_date']}", self::ink2Due($y['end_date']), $y['start_date'], $y['end_date']);
            }
            if ($isAb && $on('annual_report')) {
                $add('annual_report', "ar:{$y['end_date']}", self::annualReportDue($y['end_date']), $y['start_date'], $y['end_date']);
            }
        }
        // Employer returns follow calendar months, not fiscal years: every month whose deadline is in the window.
        if ($on('agi')) {
            $m = (new \DateTimeImmutable($from))->modify('first day of -2 months');
            $stop = (new \DateTimeImmutable($to));
            while ($m <= $stop) {
                $ym = $m->format('Y-m');
                $add('agi', "agi:$ym", self::agiDue($ym), $m->format('Y-m-01'), $m->format('Y-m-t'));
                $m = $m->modify('+1 month');
            }
        }
        usort($out, fn ($a, $b) => [$a['due'], $a['kind']] <=> [$b['due'], $b['kind']]);
        return $out;
    }

    /** Days from $today to $due (negative = late). */
    public static function daysLeft(string $today, string $due): int
    {
        return (int) (new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($due))->format('%r%a');
    }

    /** The date itself, or the next day that is neither a weekend nor a Swedish public holiday. */
    public static function workday(string $date): string
    {
        $d = new \DateTimeImmutable($date);
        while ((int) $d->format('N') >= 6 || self::isHoliday($d)) {
            $d = $d->modify('+1 day');
        }
        return $d->format('Y-m-d');
    }

    /** Swedish public holidays, plus midsummer, Christmas and New Year's Eve (treated as holidays by Skatteverket). */
    public static function isHoliday(\DateTimeImmutable $d): bool
    {
        $md = $d->format('m-d');
        if (in_array($md, ['01-01', '01-06', '05-01', '06-06', '12-24', '12-25', '12-26', '12-31'], true)) {
            return true;
        }
        $y = (int) $d->format('Y');
        $easter = self::easter($y);
        foreach (['-2 days', '+1 day', '+39 days'] as $offset) { // Good Friday, Easter Monday, Ascension
            if ($easter->modify($offset)->format('m-d') === $md) {
                return true;
            }
        }
        // Midsummer Eve: the Friday between 19 and 25 June.
        return $d->format('n') === '6' && (int) $d->format('j') >= 19 && (int) $d->format('j') <= 25 && $d->format('N') === '5';
    }

    /** Easter Sunday (Gregorian, anonymous algorithm), so the calendar extension is not needed. */
    private static function easter(int $y): \DateTimeImmutable
    {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
        $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day));
    }
}
