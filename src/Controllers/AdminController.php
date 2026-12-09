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
        $stats = [
            'tenants' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_tenants'),
            'active_tenants' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_tenants WHERE status = \'active\''),
            'users' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_users'),
            'vouchers' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE status = \'posted\''),
            'vouchers_30d' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE status = \'posted\' AND posted_at > UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'attachments_mb' => round((int) Db::value('SELECT COALESCE(SUM(size_bytes),0) FROM bookkeeping_attachments') / 1048576, 1),
            'logins_7d' => (int) Db::value('SELECT COUNT(*) FROM bookkeeping_users WHERE last_login_at > UTC_TIMESTAMP() - INTERVAL 7 DAY'),
        ];
        $clients = Db::all(
            'SELECT c.*, (SELECT COUNT(*) FROM bookkeeping_tenants t WHERE t.client_id = c.id) AS companies,
                    (SELECT GROUP_CONCAT(COALESCE(u.email, cu.invited_email) SEPARATOR \', \') FROM bookkeeping_client_users cu LEFT JOIN bookkeeping_users u ON u.id = cu.user_id WHERE cu.client_id = c.id) AS admins
             FROM bookkeeping_clients c ORDER BY c.name'
        );
        $tenants = Db::all(
            'SELECT t.*, cl.name AS client_name, (SELECT COUNT(*) FROM bookkeeping_memberships m WHERE m.tenant_id = t.id) AS members,
                    (SELECT COUNT(*) FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id AND v.status = \'posted\') AS vouchers,
                    (SELECT MAX(v.updated_at) FROM bookkeeping_vouchers v WHERE v.tenant_id = t.id) AS last_activity
             FROM bookkeeping_tenants t LEFT JOIN bookkeeping_clients cl ON cl.id = t.client_id ORDER BY cl.name, t.name'
        );
        $users = Db::all(
            'SELECT u.*, (SELECT COUNT(*) FROM bookkeeping_memberships m WHERE m.user_id = u.id) AS companies FROM bookkeeping_users u ORDER BY u.name'
        );
        $audit = Db::all(
            'SELECT l.*, u.name AS user_name, t.name AS tenant_name FROM bookkeeping_audit_log l
             LEFT JOIN bookkeeping_users u ON u.id = l.user_id LEFT JOIN bookkeeping_tenants t ON t.id = l.tenant_id
             ORDER BY l.id DESC LIMIT 30'
        );
        return $this->view('admin/index', [
            'stats' => $stats, 'clients' => $clients, 'tenants' => $tenants, 'users' => $users, 'audit' => $audit,
            'pending' => Migrator::pending(), 'php' => PHP_VERSION, 'db' => (string) Db::value('SELECT VERSION()'),
            'auth0' => Auth::auth0Enabled(),
        ]);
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
        return $this->redirect('admin');
    }

    public function createClient(Request $r): Response
    {
        Auth::requireSuperAdmin();
        ClientService::create((string) $r->input('name', ''), (string) $r->input('contact_email', ''), (string) $r->input('admin_email', ''));
        $this->flash('client.created');
        return $this->redirect('admin');
    }

    public function clientStatus(Request $r): Response
    {
        Auth::requireSuperAdmin();
        ClientService::setStatus($this->intParam($r, 'id'), (string) $r->input('status'));
        $this->flash('common.saved');
        return $this->redirect('admin');
    }

    public function tenantStatus(Request $r): Response
    {
        Auth::requireSuperAdmin();
        $id = $this->intParam($r, 'id');
        $status = $r->input('status') === 'suspended' ? 'suspended' : 'active';
        Db::update('bookkeeping_tenants', ['status' => $status], ['id' => $id]);
        Audit::log($id, 'tenant', $id, 'status_' . $status);
        $this->flash('common.saved');
        return $this->redirect('admin');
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
        return $this->redirect('admin');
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
        return $this->redirect('admin');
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
        return $this->redirect('admin');
    }
}
