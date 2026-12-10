<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\ClientService;
use App\Services\TenantService;

/** Super admin: all tenants, all users, platform health. */
final class AdminController extends Controller
{
    public function index(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $attention = [];
        foreach (Db::all('SELECT id, name FROM bookkeeping_clients WHERE status <> \'active\' ORDER BY name') as $c) {
            $attention[] = ['type' => 'client_suspended', 'name' => $c['name'], 'url' => url('clients/' . $c['id'])];
        }
        foreach (Db::all('SELECT id, name FROM bookkeeping_tenants WHERE status <> \'active\' ORDER BY name') as $t) {
            $attention[] = ['type' => 'company_suspended', 'name' => $t['name'], 'url' => url('admin/companies')];
        }
        foreach (Db::all('SELECT cu.invited_email, c.id, c.name FROM bookkeeping_client_users cu JOIN bookkeeping_clients c ON c.id = cu.client_id WHERE cu.user_id IS NULL ORDER BY c.name') as $i) {
            $attention[] = ['type' => 'invite_pending', 'name' => $i['invited_email'] . ' · ' . $i['name'], 'url' => url('clients/' . $i['id'])];
        }
        foreach (Db::all(
            'SELECT t.id, t.name FROM bookkeeping_tenants t WHERE t.status = \'active\' AND t.is_test = 0
             AND NOT EXISTS (SELECT 1 FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id AND v.updated_at > UTC_TIMESTAMP() - INTERVAL 30 DAY) ORDER BY t.name'
        ) as $t) {
            $attention[] = ['type' => 'company_idle', 'name' => $t['name'], 'url' => url('admin/companies')];
        }
        return $this->view('admin/index', [
            'stats' => self::stats(), 'attention' => $attention, 'pending' => Migrator::pending(), 'auth0' => Auth::auth0Enabled(),
            'audit' => self::audit(null, 8), 'ai' => array_slice(self::aiUsage(), 0, 5),
            'clientCount' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_clients'),
        ]);
    }

    public function clients(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $clients = Db::all(
            'SELECT c.*, (SELECT COUNT(*) FROM bookkeeping_tenants t WHERE t.client_id = c.id) AS companies,
                    (SELECT GROUP_CONCAT(COALESCE(u.email, cu.invited_email) SEPARATOR \', \') FROM bookkeeping_client_users cu LEFT JOIN bookkeeping_users u ON u.id = cu.user_id WHERE cu.client_id = c.id) AS admins,
                    (SELECT MAX(v.updated_at) FROM bookkeeping_vouchers v JOIN bookkeeping_tenants t ON t.id = v.tenant_id WHERE t.client_id = c.id) AS last_activity
             FROM bookkeeping_clients c ORDER BY c.name'
        );
        return $this->view('admin/clients', ['clients' => $clients]);
    }

    public function companies(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $clientId = (int) $r->input('client', 0);
        $tenants = Db::all(
            'SELECT t.*, cl.name AS client_name, (SELECT COUNT(*) FROM bookkeeping_memberships m WHERE m.tenant_id = t.id) AS members,
                    (SELECT COUNT(*) FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id AND v.status = \'posted\') AS vouchers,
                    (SELECT COUNT(*) FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id AND v.status = \'draft\') AS drafts,
                    (SELECT MAX(v.updated_at) FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id) AS last_activity
             FROM bookkeeping_tenants t LEFT JOIN bookkeeping_clients cl ON cl.id = t.client_id'
             . ($clientId ? ' WHERE t.client_id = ' . $clientId : '') . ' ORDER BY cl.name, t.name'
        );
        return $this->view('admin/companies', [
            'tenants' => $tenants, 'clientId' => $clientId,
            'clients' => Db::all('SELECT id, name FROM bookkeeping_clients ORDER BY name'),
        ]);
    }

    public function users(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $users = Db::all(
            'SELECT u.*, (SELECT COUNT(*) FROM bookkeeping_memberships m WHERE m.user_id = u.id) AS companies,
                    (SELECT GROUP_CONCAT(c.name SEPARATOR \', \') FROM bookkeeping_client_users cu JOIN bookkeeping_clients c ON c.id = cu.client_id WHERE cu.user_id = u.id) AS client_names
             FROM bookkeeping_users u ORDER BY u.name'
        );
        return $this->view('admin/users', ['users' => $users]);
    }

    public function activity(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $tenantId = (int) $r->input('company', 0);
        return $this->view('admin/activity', [
            'audit' => self::audit($tenantId ?: null, 200), 'tenantId' => $tenantId,
            'tenants' => Db::all('SELECT id, name FROM bookkeeping_tenants ORDER BY name'),
        ]);
    }

    public function system(Request $r): Response
    {
        Auth::requireSuperAdmin();
        return $this->view('admin/system', [
            'pending' => Migrator::pending(), 'php' => PHP_VERSION, 'db' => (string) Db::value('SELECT VERSION()'),
            'auth0' => Auth::auth0Enabled(), 'aiEnabled' => \App\Services\ReceiptAiService::enabled(),
            'aiLimit' => \App\Services\AiUsageService::limitUsd(), 'ai' => self::aiUsage(),
            'selfSignup' => (bool) \App\Core\App::config('allow_self_signup', false), 'stats' => self::stats(),
        ]);
    }

    private static function stats(): array
    {
        return [
            'clients' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_clients'),
            'active_clients' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_clients WHERE status = \'active\''),
            'tenants' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_tenants'),
            'active_tenants' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_tenants WHERE status = \'active\''),
            'test_tenants' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_tenants WHERE is_test = 1'),
            'users' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_users'),
            'vouchers' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE status = \'posted\''),
            'vouchers_30d' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE status = \'posted\' AND posted_at > UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'attachments_mb' => round((int) Db::value('SELECT COALESCE(SUM(size_bytes),0) FROM bookkeeping_attachments') / 1048576, 1),
            'logins_7d' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_users WHERE last_login_at > UTC_TIMESTAMP() - INTERVAL 7 DAY'),
        ];
    }

    private static function audit(?int $tenantId, int $limit): array
    {
        return Db::all(
            'SELECT l.*, u.name AS user_name, t.name AS tenant_name FROM bookkeeping_audit_log l
             LEFT JOIN bookkeeping_users u ON u.id = l.user_id LEFT JOIN bookkeeping_tenants t ON t.id = l.tenant_id'
            . ($tenantId ? ' WHERE l.tenant_id = ' . $tenantId : '') . ' ORDER BY l.id DESC LIMIT ' . $limit
        );
    }

    /** This month's AI usage per client (or client-less company), most expensive first. */
    private static function aiUsage(): array
    {
        $rows = [];
        foreach (Db::all('SELECT scope FROM bookkeeping_ai_usage WHERE month = ?', [date('Y-m')]) as $u) {
            $id = (int) substr($u['scope'], 1);
            $isClient = $u['scope'][0] === 'c';
            $name = (string) Db::value($isClient ? 'SELECT name FROM bookkeeping_clients WHERE id = ?' : 'SELECT name FROM bookkeeping_tenants WHERE id = ?', [$id]);
            $tenantId = $isClient ? (int) Db::value('SELECT id FROM bookkeeping_tenants WHERE client_id = ? ORDER BY id LIMIT 1', [$id]) : $id;
            if (!$tenantId) {
                continue;
            }
            $rows[] = ['name' => $name !== '' ? $name : $u['scope']] + \App\Services\AiUsageService::current($tenantId);
        }
        usort($rows, fn ($a, $b) => $b['cost_usd'] <=> $a['cost_usd']);
        return $rows;
    }

    public function createTenant(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $ownerEmail = trim((string) $r->input('owner_email', ''));
        $id = TenantService::create($r->post, null);
        if ($ownerEmail !== '') {
            TenantService::invite($id, $ownerEmail, 'owner');
        } else {
            Db::insert('bookkeeping_memberships', ['tenant_id' => $id, 'user_id' => Auth::id(), 'role' => 'owner']);
        }
        $this->flash('company.created');
        return $this->redirect('admin/companies');
    }

    public function createClient(Request $r): Response
    {
        Auth::requireSuperAdmin();
        ClientService::create((string) $r->input('name', ''), (string) $r->input('contact_email', ''), (string) $r->input('admin_email', ''));
        $this->flash('client.created');
        return $this->redirect('admin/clients');
    }

    public function clientStatus(Request $r): Response
    {
        Auth::requireSuperAdmin();
        ClientService::setStatus($this->intParam($r, 'id'), (string) $r->input('status'));
        $this->flash('common.saved');
        return $this->redirect('admin/clients');
    }

    public function tenantStatus(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        $status = $r->input('status') === 'suspended' ? 'suspended' : 'active';
        Db::update('bookkeeping_tenants', ['status' => $status], ['id' => $id]);
        Audit::log($id, 'tenant', $id, 'status_' . $status);
        $this->flash('common.saved');
        return $this->redirect('admin/companies');
    }

    /** Switch the Bokföring or Fakturering module on/off for one company. Data is kept either way. */
    public function tenantModule(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        $module = (string) $r->input('module', '');
        if (!in_array($module, Tenant::MODULES, true)) {
            throw new \App\Core\HttpException(400);
        }
        $on = $r->input('on') === '1' ? 1 : 0;
        $name = (string) Db::value('SELECT name FROM bookkeeping_tenants WHERE id = ?', [$id]);
        if ($name === '') {
            throw new \App\Core\HttpException(404);
        }
        Db::update('bookkeeping_tenants', ['module_' . $module => $on], ['id' => $id]);
        Audit::log($id, 'tenant', $id, 'module_' . $module . ($on ? '_on' : '_off'));
        $this->flash('module.saved', ['module' => t('module.' . $module), 'state' => t($on ? 'module.on_state' : 'module.off_state'), 'company' => $name]);
        $back = (int) $r->input('client', 0);
        return $this->redirect('admin/companies', $back ? ['client' => $back] : []);
    }

    public function enterTenant(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        Tenant::switchTo($id);
        Audit::log($id, 'tenant', $id, 'super_admin_entered');
        return $this->redirect('/');
    }

    public function toggleAdmin(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        if ($id === Auth::id()) {
            throw new ValidationException('admin.cannot_change_self');
        }
        Db::run('UPDATE bookkeeping_users SET is_super_admin = 1 - is_super_admin WHERE id = ?', [$id]);
        Audit::log(null, 'user', $id, 'super_admin_toggled');
        $this->flash('common.saved');
        return $this->redirect('admin/users');
    }

    public function toggleActive(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        if ($id === Auth::id()) {
            throw new ValidationException('admin.cannot_change_self');
        }
        Db::run('UPDATE bookkeeping_users SET is_active = 1 - is_active WHERE id = ?', [$id]);
        Audit::log(null, 'user', $id, 'active_toggled');
        $this->flash('common.saved');
        return $this->redirect('admin/users');
    }

    /** First-time setup without login: /install?key=<setup_key from config.php>. Creates bookkeeping_* tables. */
    public function install(Request $r): Response
    {
        $key = (string) \App\Core\App::config('setup_key', '');
        if (strlen($key) < 16 || !hash_equals($key, (string) $r->input('key', ''))) {
            throw new \App\Core\HttpException(404);
        }
        $applied = Migrator::migrate();
        return new Response('<!DOCTYPE html><meta charset="utf-8"><body style="font-family:system-ui;padding:40px">'
            . '<h1>Cass Bookkeeping</h1><p>' . ($applied ? 'Applied: ' . e(implode(', ', $applied)) : 'Database is up to date.') . '</p>'
            . '<p><a href="' . e(url('login')) . '">Sign in →</a></p><p style="color:#888">Remove setup_key from config.php when done.</p>');
    }

    public function migrate(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $applied = Migrator::migrate();
        Audit::log(null, 'system', null, 'migrated', null, $applied);
        $this->flash('admin.migrated', ['count' => count($applied)]);
        return $this->redirect('admin/system');
    }
}
