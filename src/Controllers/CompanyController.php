<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\TenantService;

final class CompanyController extends Controller
{
    /** Company picker: all companies the user can access. */
    public function list(Request $r): Response
    {
        $user = Auth::require();
        $companies = $user['is_super_admin']
            ? Db::all('SELECT t.*, COALESCE(m.role, \'owner\') AS role FROM bookkeeping_tenants t LEFT JOIN bookkeeping_memberships m ON m.tenant_id = t.id AND m.user_id = ? ORDER BY m.role IS NULL, t.name', [$user['id']])
            : Db::all('SELECT t.*, m.role FROM bookkeeping_memberships m JOIN bookkeeping_tenants t ON t.id = m.tenant_id WHERE m.user_id = ? ORDER BY t.name', [$user['id']]);
        return $this->view('company/list', ['companies' => $companies]);
    }

    public function switch(Request $r): Response
    {
        Auth::require();
        if (!Tenant::switchTo((int) $r->input('tenant_id', 0))) {
            throw new HttpException(403);
        }
        return $this->redirect('/');
    }

    public function create(Request $r): Response
    {
        Auth::require();
        return $this->view('company/form', ['company' => ['vat_registered' => 1, 'f_skatt' => 1, 'vat_period' => 'quarter', 'fiscal_year_start_month' => 1, 'legal_form' => 'AB', 'accounting_standard' => 'K2', 'accounting_method' => 'invoice', 'country' => 'SE'], 'isNew' => true, 'firstYear' => (int) date('Y')]);
    }

    public function store(Request $r): Response
    {
        $user = Auth::require();
        if (!$user['is_super_admin'] && !\App\Core\App::config('allow_self_signup', true)) {
            throw new HttpException(403);
        }
        $firstYear = (int) $r->input('first_year', date('Y'));
        $id = TenantService::create($r->post, (int) $user['id'], $firstYear >= 2000 && $firstYear <= 2100 ? $firstYear : null);
        Tenant::switchTo($id);
        $this->flash('company.created');
        return $this->redirect('/');
    }

    public function edit(Request $r): Response
    {
        $tenant = $this->tenant();
        return $this->view('company/form', ['company' => $tenant, 'isNew' => false]);
    }

    public function update(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        TenantService::update(Tenant::id(), $r->post);
        Tenant::reload();
        $this->flash('common.saved');
        return $this->redirect('company');
    }

    public function members(Request $r): Response
    {
        $this->tenant();
        return $this->view('company/members', ['members' => TenantService::members(Tenant::id())]);
    }

    public function invite(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        TenantService::invite(Tenant::id(), (string) $r->input('email', ''), (string) $r->input('role', 'bookkeeper'));
        $this->flash('members.invited');
        return $this->redirect('company/members');
    }

    public function role(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        TenantService::setRole(Tenant::id(), $this->intParam($r, 'id'), (string) $r->input('role', ''));
        $this->flash('common.saved');
        return $this->redirect('company/members');
    }

    public function remove(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        TenantService::removeMember(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('members.removed');
        return $this->redirect('company/members');
    }

    public function audit(Request $r): Response
    {
        $this->tenant();
        $page = max(1, (int) $r->input('page', 1));
        $rows = Db::all(
            'SELECT l.*, u.name AS user_name FROM bookkeeping_audit_log l LEFT JOIN bookkeeping_users u ON u.id = l.user_id
             WHERE l.tenant_id = ? ORDER BY l.id DESC LIMIT 101 OFFSET ' . (($page - 1) * 100),
            [Tenant::id()]
        );
        return $this->view('company/audit', ['rows' => array_slice($rows, 0, 100), 'page' => $page, 'more' => count($rows) > 100]);
    }
}
