<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\AccountService;
use App\Services\FiscalYearService;

final class YearController extends Controller
{
    public function index(Request $r): Response
    {
        $tenant = $this->tenant();
        $years = FiscalYearService::all(Tenant::id());
        foreach ($years as &$y) {
            $y['vouchers'] = (int) \App\Core\Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE fiscal_year_id = ? AND status = \'posted\'', [$y['id']]);
            $y['drafts'] = (int) \App\Core\Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE fiscal_year_id = ? AND status = \'draft\'', [$y['id']]);
            $y['has_previous'] = FiscalYearService::previous(Tenant::id(), $y) !== null;
        }
        return $this->view('years/index', ['years' => $years, 'tenant' => $tenant]);
    }

    public function store(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        FiscalYearService::create(Tenant::id(), (string) $r->input('start_date'), (string) $r->input('end_date'));
        $this->flash('years.created');
        return $this->redirect('years');
    }

    public function next(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = FiscalYearService::createNext(Tenant::id());
        $_SESSION['year'][Tenant::id()] = $id;
        $this->flash('years.created');
        return $this->redirect('years');
    }

    public function lock(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        FiscalYearService::lockThrough(Tenant::id(), $this->intParam($r, 'id'), (string) $r->input('through'));
        $this->flash('years.locked');
        return $this->redirect('years');
    }

    public function close(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        FiscalYearService::close(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('years.closed');
        return $this->redirect('years');
    }

    public function carryOver(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $year = FiscalYearService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$year) {
            throw new ValidationException('error.no_year');
        }
        FiscalYearService::assertWritable($year, $year['start_date']);
        $n = FiscalYearService::carryOver(Tenant::id(), (int) $year['id']);
        $this->flash('years.carried_over', ['count' => $n]);
        return $this->redirect('years/' . $year['id'] . '/opening');
    }

    public function opening(Request $r): Response
    {
        $this->tenant();
        $year = FiscalYearService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$year) {
            throw new ValidationException('error.no_year');
        }
        $accounts = array_filter(AccountService::all(Tenant::id(), true), fn ($a) => $a['number'] < 3000);
        return $this->view('years/opening', [
            'year' => $year,
            'balances' => FiscalYearService::openingBalances(Tenant::id(), (int) $year['id']),
            'accounts' => $accounts,
            'locked' => FiscalYearService::isLocked($year, $year['start_date']),
        ]);
    }

    public function saveOpening(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $yid = $this->intParam($r, 'id');
        $bal = [];
        foreach ((array) $r->input('ib', []) as $acc => $val) {
            $ore = Money::parse($val) ?? 0;
            if ($ore !== 0 && ctype_digit((string) $acc)) {
                $bal[(int) $acc] = $ore;
            }
        }
        FiscalYearService::setOpeningBalances(Tenant::id(), $yid, $bal);
        $this->flash('common.saved');
        return $this->redirect('years/' . $yid . '/opening');
    }
}
