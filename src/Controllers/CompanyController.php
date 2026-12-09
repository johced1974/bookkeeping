<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\ClientService;
use App\Services\TenantService;

final class CompanyController extends Controller
{
    /** Company picker: all companies the user can access. */
    public function list(Request $r): Response
    {
        $user = Auth::require();
        $companies = ClientService::accessibleCompanies((int) $user['id']);
        return $this->view('company/list', [
            'companies' => $companies,
            'clients' => ClientService::forUser((int) $user['id']),
            'canCreate' => $this->canCreateCompany($user),
        ]);
    }

    public function switch(Request $r): Response
    {
        Auth::require();
        if (!Tenant::switchTo((int) $r->input('tenant_id', 0))) {
            throw new HttpException(403);
        }
        return $this->redirect('/');
    }

    private function canCreateCompany(array $user): bool
    {
        return $user['is_super_admin'] || ClientService::forUser((int) $user['id']) || (bool) \App\Core\App::config('allow_self_signup', false);
    }

    /** Clients the user may create a company in (super admins: all). */
    private function creatableClients(array $user): array
    {
        return $user['is_super_admin']
            ? Db::all('SELECT * FROM bookkeeping_clients ORDER BY name')
            : ClientService::forUser((int) $user['id']);
    }

    public function create(Request $r): Response
    {
        $user = Auth::require();
        if (!$this->canCreateCompany($user)) {
            throw new HttpException(403);
        }
        return $this->view('company/form', ['clients' => $this->creatableClients($user), 'selectedClient' => (int) $r->input('client', 0), 'company' => ['vat_registered' => 1, 'f_skatt' => 1, 'vat_period' => 'quarter', 'fiscal_year_start_month' => 1, 'legal_form' => 'AB', 'accounting_standard' => 'K2', 'accounting_method' => 'invoice', 'country' => 'SE'], 'isNew' => true, 'firstYear' => (int) date('Y')]);
    }

    public function store(Request $r): Response
    {
        $user = Auth::require();
        if (!$this->canCreateCompany($user)) {
            throw new HttpException(403);
        }
        $allowed = array_map(fn ($c) => (int) $c['id'], $this->creatableClients($user));
        $clientId = (int) $r->input('client_id', 0);
        if ($clientId && !in_array($clientId, $allowed, true)) {
            throw new HttpException(403);
        }
        if (!$clientId && count($allowed) === 1 && !$user['is_super_admin']) {
            $clientId = $allowed[0];
        }
        $firstYear = (int) $r->input('first_year', date('Y'));
        $id = Db::transaction(function () use ($r, $user, $clientId, $firstYear) {
            // A self-signed-up user without a client gets their own client, named after the first company.
            if (!$clientId && !$user['is_super_admin']) {
                $clientId = ClientService::create((string) ($r->post['name'] ?? ''), (string) $user['email'], null, (int) $user['id']);
            }
            return TenantService::create($r->post, (int) $user['id'], $firstYear >= 2000 && $firstYear <= 2100 ? $firstYear : null, $clientId ?: null);
        });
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

    public function deleteTest(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $id = Tenant::id();
        if (trim((string) $r->input('confirm_name', '')) !== Tenant::current()['name']) {
            $this->flash('company.delete_confirm_mismatch', [], 'error');
            return $this->redirect('company');
        }
        TenantService::deleteTest($id);
        Tenant::clear();
        $this->flash('company.test_deleted');
        return $this->redirect('companies');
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
