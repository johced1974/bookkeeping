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

    public function income(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [$from, $to] = $this->range($r, $year);
        return $this->view('reports/income', ['year' => $year, 'from' => $from, 'to' => $to, 'report' => ReportService::incomeStatement(Tenant::id(), $year, $from, $to)]);
    }

    public function balance(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        [, $to] = $this->range($r, $year);
        return $this->view('reports/balance', ['year' => $year, 'to' => $to, 'report' => ReportService::balanceSheet(Tenant::id(), $year, $to)]);
    }
}
