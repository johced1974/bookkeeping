<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;

/**
 * Clients (kunder): customers of the platform owner. A client owns one or more companies.
 * Client admins can create companies in the client, see all of them and invite other client admins.
 */
final class ClientService
{
    public static function create(string $name, string $contactEmail = '', ?string $adminEmail = null, ?int $adminUserId = null): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new ValidationException('client.name_required');
        }
        $contactEmail = mb_strtolower(trim($contactEmail));
        if ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException('error.email');
        }
        return Db::transaction(function () use ($name, $contactEmail, $adminEmail, $adminUserId) {
            $id = Db::insert('bookkeeping_clients', ['name' => mb_substr($name, 0, 191), 'contact_email' => $contactEmail]);
            Audit::log(null, 'client', $id, 'created', null, ['name' => $name]);
            if ($adminUserId) {
                Db::insert('bookkeeping_client_users', ['client_id' => $id, 'user_id' => $adminUserId, 'role' => 'admin']);
            }
            if ($adminEmail !== null && trim($adminEmail) !== '') {
                self::invite($id, $adminEmail);
            }
            return $id;
        });
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_clients WHERE id = ?', [$id]);
    }

    /** Clients where the user is admin. */
    public static function forUser(int $userId): array
    {
        return Db::all(
            'SELECT c.* FROM bookkeeping_clients c JOIN bookkeeping_client_users cu ON cu.client_id = c.id
             WHERE cu.user_id = ? AND cu.role = \'admin\' ORDER BY c.name',
            [$userId]
        );
    }

    public static function isAdmin(int $userId, ?int $clientId): bool
    {
        if (!$clientId) {
            return false;
        }
        return (bool) Db::value('SELECT 1 FROM bookkeeping_client_users WHERE client_id = ? AND user_id = ? AND role = \'admin\'', [$clientId, $userId]);
    }

    public static function users(int $clientId): array
    {
        return Db::all(
            'SELECT cu.*, u.name, u.email, u.last_login_at FROM bookkeeping_client_users cu LEFT JOIN bookkeeping_users u ON u.id = cu.user_id
             WHERE cu.client_id = ? ORDER BY u.name, cu.invited_email',
            [$clientId]
        );
    }

    public static function companies(int $clientId): array
    {
        return Db::all('SELECT * FROM bookkeeping_tenants WHERE client_id = ? ORDER BY name', [$clientId]);
    }

    /** Invite a client admin by e-mail; linked immediately if the user exists, otherwise on first login. */
    public static function invite(int $clientId, string $email): void
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException('error.email');
        }
        $user = Db::one('SELECT id FROM bookkeeping_users WHERE email = ?', [$email]);
        if ($user) {
            if (Db::value('SELECT 1 FROM bookkeeping_client_users WHERE client_id = ? AND user_id = ?', [$clientId, $user['id']])) {
                throw new ValidationException('error.already_member');
            }
            Db::insert('bookkeeping_client_users', ['client_id' => $clientId, 'user_id' => $user['id'], 'role' => 'admin']);
        } else {
            if (Db::value('SELECT 1 FROM bookkeeping_client_users WHERE client_id = ? AND user_id IS NULL AND invited_email = ?', [$clientId, $email])) {
                throw new ValidationException('error.already_member');
            }
            Db::insert('bookkeeping_client_users', ['client_id' => $clientId, 'invited_email' => $email, 'role' => 'admin']);
        }
        Audit::log(null, 'client', $clientId, 'invited', null, ['email' => $email]);
    }

    public static function removeUser(int $clientId, int $clientUserId): void
    {
        $row = Db::one('SELECT * FROM bookkeeping_client_users WHERE id = ? AND client_id = ?', [$clientUserId, $clientId]);
        if (!$row) {
            throw new ValidationException('error.not_found');
        }
        $others = Db::value('SELECT COUNT(*) FROM bookkeeping_client_users WHERE client_id = ? AND user_id IS NOT NULL AND id <> ?', [$clientId, $clientUserId]);
        if ($row['user_id'] && !$others) {
            throw new ValidationException('client.last_admin');
        }
        Db::run('DELETE FROM bookkeeping_client_users WHERE id = ?', [$clientUserId]);
        Audit::log(null, 'client', $clientId, 'removed', $row, null);
    }

    /** Called at login: link pending client invitations sent to this e-mail. */
    public static function claimInvites(int $userId, string $email): void
    {
        foreach (Db::all('SELECT id, client_id FROM bookkeeping_client_users WHERE user_id IS NULL AND invited_email = ?', [$email]) as $p) {
            if (Db::value('SELECT 1 FROM bookkeeping_client_users WHERE client_id = ? AND user_id = ?', [$p['client_id'], $userId])) {
                Db::run('DELETE FROM bookkeeping_client_users WHERE id = ?', [$p['id']]);
            } else {
                Db::update('bookkeeping_client_users', ['user_id' => $userId], ['id' => $p['id']]);
            }
        }
    }

    public static function setStatus(int $clientId, string $status): void
    {
        $status = $status === 'suspended' ? 'suspended' : 'active';
        Db::update('bookkeeping_clients', ['status' => $status], ['id' => $clientId]);
        Audit::log(null, 'client', $clientId, 'status_' . $status);
    }

    /** All companies a user can open: direct memberships plus every company of clients they administer. */
    public static function accessibleCompanies(int $userId): array
    {
        return Db::all(
            'SELECT t.*, c.name AS client_name, c.status AS client_status,
                    COALESCE(m.role, IF(cu.id IS NOT NULL, \'owner\', NULL)) AS role
             FROM bookkeeping_tenants t
             LEFT JOIN bookkeeping_clients c ON c.id = t.client_id
             LEFT JOIN bookkeeping_memberships m ON m.tenant_id = t.id AND m.user_id = ?
             LEFT JOIN bookkeeping_client_users cu ON cu.client_id = t.client_id AND cu.user_id = ? AND cu.role = \'admin\'
             WHERE m.id IS NOT NULL OR cu.id IS NOT NULL
             ORDER BY c.name, t.name',
            [$userId, $userId]
        );
    }
}
