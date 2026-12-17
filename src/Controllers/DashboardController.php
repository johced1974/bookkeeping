<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\FiscalYearService;
use App\Services\ReportService;
use App\Services\VatReportService;

final class DashboardController extends Controller
{
    public function index(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $tid = (int) $tenant['id'];
        $today = date('Y-m-d');
        $income = ReportService::incomeStatement($tid, $year, $year['start_date'], $year['end_date']);
        $tb = ReportService::trialBalance($tid, $year, $year['start_date'], $year['end_date']);
        $cash = 0;
        foreach ($tb['rows'] as $row) {
            if ($row['number'] >= 1900 && $row['number'] <= 1999) {
                $cash += $row['closing'];
            }
        }
        // Monthly revenue and expenses for the chart
        $monthly = Db::all(
            "SELECT DATE_FORMAT(v.voucher_date, '%Y-%m') AS ym,
                    SUM(CASE WHEN r.account_number BETWEEN 3000 AND 3999 THEN r.credit_ore - r.debit_ore ELSE 0 END) AS revenue,
                    SUM(CASE WHEN r.account_number BETWEEN 4000 AND 7999 THEN r.debit_ore - r.credit_ore ELSE 0 END) AS expenses
             FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
             WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND v.status = 'posted'
             GROUP BY ym ORDER BY ym",
            [$tid, $year['id']]
        );
        $periods = FiscalYearService::vatPeriods($year, $tenant['vat_period']);
        $currentVat = null;
        foreach ($periods as $p) {
            if ($today >= $p[0] && $today <= $p[1]) {
                $currentVat = $p;
            }
        }
        $currentVat ??= end($periods) ?: null;
        $vat = $currentVat ? VatReportService::compute($tid, $currentVat[0], $currentVat[1]) : null;
        $drafts = Db::all('SELECT id, voucher_date, description, updated_at FROM bookkeeping_vouchers WHERE tenant_id = ? AND status = \'draft\' ORDER BY updated_at DESC LIMIT 5', [$tid]);
        $recent = Db::all('SELECT id, series, number, voucher_date, description FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND status = \'posted\' ORDER BY posted_at DESC, id DESC LIMIT 6', [$tid, $year['id']]);
        $counts = Db::one('SELECT SUM(status = \'posted\') AS posted, SUM(status = \'draft\') AS drafts FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ?', [$tid, $year['id']]);
        $sinv = \App\Services\SupplierInvoiceService::reminders($tid);
        $unmatched = count(\App\Services\PaymentLinkService::unmatched($tid));
        // Filing deadlines within two weeks, or late and not done. Empty before migration 070 has run.
        try {
            $deadlines = array_values(array_filter(\App\Services\ReminderService::openDeadlines($tid, $today), fn ($d) => $d['days_left'] <= 14));
        } catch (\PDOException) {
            $deadlines = [];
        }
        return $this->view('dashboard', compact('tenant', 'year', 'income', 'cash', 'monthly', 'vat', 'currentVat', 'drafts', 'recent', 'counts', 'sinv', 'unmatched', 'deadlines'));
    }

    public function selectYear(Request $r): Response
    {
        $this->tenant();
        $id = (int) $r->input('year_id', 0);
        if (FiscalYearService::find(Tenant::id(), $id)) {
            $_SESSION['year'][Tenant::id()] = $id;
        }
        return $this->back($r);
    }
}
