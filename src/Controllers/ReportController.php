<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\FiscalYearService;
use App\Services\ReportService;
use App\Services\VatReportService;

final class ReportController extends Controller
{
    private function range(Request $r, array $year): array
    {
        $from = $this->date($r->input('from'), $year['start_date']);
        $to = $this->date($r->input('to'), $year['end_date']);
        $from = max($from, $year['start_date']);
        $to = min($to, $year['end_date']);
        return [$from, max($from, $to)];
    }

    public function index(Request $r): Response
    {
        $this->tenant();
        return $this->view('reports/index', ['year' => $this->year()]);
    }

    public function vat(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $periods = FiscalYearService::vatPeriods($year, $tenant['vat_period']);
        $sel = (int) $r->input('p', -1);
        if (!isset($periods[$sel])) {
            $sel = 0;
            $today = date('Y-m-d');
            foreach ($periods as $i => $p) {
                if ($p[1] < $today) {
                    $sel = $i; // latest finished period
                }
            }
        }
        [$from, $to] = $periods[$sel];
        if ($r->input('from') && $r->input('to')) {
            [$from, $to] = $this->range($r, $year);
            $sel = -1;
        }
        $report = VatReportService::compute(Tenant::id(), $from, $to);
        $existing = VatReportService::existingReturn(Tenant::id(), $from, $to);
        $dueNote = self::dueDate($to, $tenant['vat_period']);
        return $this->view('reports/vat', compact('tenant', 'year', 'periods', 'sel', 'from', 'to', 'report', 'existing', 'dueNote') + ['returns' => VatReportService::returns(Tenant::id())]);
    }

    /** Approximate filing deadline (12th of the second month after the period; 26th for yearly ≤ 1 MSEK is not handled). */
    private static function dueDate(string $periodEnd, string $vatPeriod): string
    {
        $d = new \DateTimeImmutable($periodEnd);
        if ($vatPeriod === 'year') {
            return $d->modify('first day of +2 months')->format('Y-m') . '-26';
        }
        return $d->modify('first day of +2 months')->format('Y-m') . '-12';
    }

    /** Download the VAT return as an eSKD file. A settled period uses the frozen boxes, so the file matches what was booked. */
    public function vatFile(Request $r): Response
    {
        $tenant = $this->tenant();
        $from = $this->date($r->input('from'), '');
        $to = $this->date($r->input('to'), '');
        if ($from === '' || $to === '' || $from > $to) {
            throw new \App\Core\ValidationException('error.invalid_date');
        }
        $existing = VatReportService::existingReturn(Tenant::id(), $from, $to);
        $boxes = $existing
            ? (json_decode($existing['boxes_json'], true) ?: [])
            : VatReportService::compute(Tenant::id(), $from, $to)['boxes'];
        $xml = VatReportService::eskdXml((string) $tenant['org_nr'], $to, $boxes);
        $name = 'momsdeklaration_' . preg_replace('/\D/', '', (string) $tenant['org_nr']) . '_' . substr(str_replace('-', '', $to), 0, 6) . '.xml';
        return Response::download($xml, $name, 'application/xml; charset=ISO-8859-1');
    }

    public function settleVat(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $from = $this->date($r->input('from'), '');
        $to = $this->date($r->input('to'), '');
        if ($from === '' || $to === '') {
            throw new \App\Core\ValidationException('error.invalid_date');
        }
        $date = $this->date($r->input('date'), $to);
        $vid = VatReportService::settle(Tenant::id(), $from, $to, $date, (bool) $r->input('lock'));
        $this->flash('vat.settled');
        return $this->redirect('vouchers/' . $vid);
    }

    public function trialBalance(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [$from, $to] = $this->range($r, $year);
        return $this->view('reports/trial_balance', ['year' => $year, 'from' => $from, 'to' => $to, 'tb' => ReportService::trialBalance(Tenant::id(), $year, $from, $to)]);
    }

    public function ledger(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [$from, $to] = $this->range($r, $year);
        $af = (int) $r->input('account_from', 0) ?: null;
        $at = (int) $r->input('account_to', 0) ?: null;
        return $this->view('reports/ledger', ['year' => $year, 'from' => $from, 'to' => $to, 'af' => $af, 'at' => $at, 'ledger' => ReportService::generalLedger(Tenant::id(), $year, $from, $to, $af, $at)]);
    }

    public function journal(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [$from, $to] = $this->range($r, $year);
        return $this->view('reports/journal', ['year' => $year, 'from' => $from, 'to' => $to, 'vouchers' => ReportService::journal(Tenant::id(), (int) $year['id'], $from, $to)]);
    }

    /**
     * Columns for the income statement / balance sheet: the selected year first, then the years
     * ticked under "Jämför med" (default: the previous year). Comparison years use the same part
     * of their year as the selected range (e.g. Jan–Jun 2026 vs Jan–Jun 2025).
     */
    private function columns(Request $r, array $year, string $from, string $to): array
    {
        $all = FiscalYearService::all(Tenant::id());
        // cmp_set marks a submitted "Jämför med" form, so unticking every year means "no comparison".
        // Without it (first visit, links, old URLs) the previous year is shown by default.
        $picked = array_filter((array) ($r->input('cmp') ?? []), fn ($v) => $v !== '');
        if (!$picked && $r->input('cmp_set') === null) {
            $prev = FiscalYearService::previous(Tenant::id(), $year);
            if (!$prev) {
                foreach ($all as $y) {
                    if ($y['end_date'] < $year['start_date'] && (!$prev || $y['end_date'] > $prev['end_date'])) {
                        $prev = $y;
                    }
                }
            }
            $ids = $prev ? [(int) $prev['id']] : [];
        } else {
            $ids = array_map('intval', array_filter((array) $picked, fn ($v) => $v !== ''));
        }
        $cols = [['year' => $year, 'from' => $from, 'to' => $to]];
        $shift = function (string $date, array $src, array $dst): string {
            $months = (new \DateTimeImmutable($src['start_date']))->diff(new \DateTimeImmutable($dst['start_date']));
            $m = $months->y * 12 + $months->m;
            $sign = $dst['start_date'] < $src['start_date'] ? '-' : '+';
            $d = (new \DateTimeImmutable($date))->modify("$sign$m months")->format('Y-m-d');
            return max($dst['start_date'], min($dst['end_date'], $d));
        };
        foreach ($all as $y) {
            if ((int) $y['id'] === (int) $year['id'] || !in_array((int) $y['id'], $ids, true)) {
                continue;
            }
            $cf = $from === $year['start_date'] ? $y['start_date'] : $shift($from, $year, $y);
            $ct = $to === $year['end_date'] ? $y['end_date'] : $shift($to, $year, $y);
            $cols[] = ['year' => $y, 'from' => $cf, 'to' => max($cf, $ct)];
        }
        return [$cols, $all, $ids];
    }

    private static function colLabel(array $c): string
    {
        $y = $c['year'];
        $full = $c['from'] === $y['start_date'] && $c['to'] === $y['end_date'];
        $name = substr($y['start_date'], 5) === '01-01' && substr($y['end_date'], 5) === '12-31' ? substr($y['start_date'], 0, 4) : substr($y['start_date'], 0, 7) . '–' . substr($y['end_date'], 0, 7);
        return $full ? $name : $name . ' (' . substr($c['from'], 5) . '–' . substr($c['to'], 5) . ')';
    }

    public function income(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [$from, $to] = $this->range($r, $year);
        [$cols, $all, $ids] = $this->columns($r, $year, $from, $to);
        $reports = array_map(fn ($c) => ReportService::incomeStatement(Tenant::id(), $c['year'], $c['from'], $c['to']), $cols);
        return $this->view('reports/income', ['year' => $year, 'from' => $from, 'to' => $to, 'report' => ReportService::columns($reports),
            'cols' => array_map(fn ($c) => $c + ['label' => self::colLabel($c)], $cols), 'allYears' => $all, 'cmpIds' => $ids]);
    }

    public function balance(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [, $to] = $this->range($r, $year);
        [$cols, $all, $ids] = $this->columns($r, $year, $year['start_date'], $to);
        $reports = array_map(fn ($c) => ReportService::balanceSheet(Tenant::id(), $c['year'], $c['to']), $cols);
        $cols = array_map(fn ($c) => $c + ['label' => $c['to'] === $c['year']['end_date'] ? self::colLabel($c) : $c['to']], $cols);
        return $this->view('reports/balance', ['year' => $year, 'to' => $to, 'report' => ReportService::columns($reports), 'cols' => $cols, 'allYears' => $all, 'cmpIds' => $ids]);
    }
}
