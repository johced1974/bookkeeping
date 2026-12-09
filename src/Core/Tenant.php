<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The company (tenant) the current user is working in. Every tenant-scoped query
 * must use Tenant::id(); there is no way to reach another tenant's rows otherwise.
 */
final class Tenant
{
    public const ROLES = ['owner', 'bookkeeper', 'readonly'];
    private static ?array $tenant = null;
    private static ?string $role = null;

    public static function set(array $tenant, string $role): void
    {
        self::$tenant = $tenant;
        self::$role = $role;
    }

    public static function clear(): void
    {
        self::$tenant = null;
        self::$role = null;
    }

    /** Resolve the tenant from the session, checking the user's membership. */
    public static function resolve(): ?array
    {
        $user = Auth::user();
        if (!$user) {
            return null;
        }
        $id = (int) ($_SESSION['tenant_id'] ?? $user['last_tenant_id'] ?? 0);
        if ($id && self::switchTo($id)) {
            return self::$tenant;
        }
        // Fall back to the first company the user belongs to.
        $first = Db::value('SELECT m.tenant_id FROM bookkeeping_memberships m JOIN bookkeeping_tenants t ON t.id = m.tenant_id WHERE m.user_id = ? AND t.status = \'active\' ORDER BY t.name LIMIT 1', [$user['id']]);
        if ($first && self::switchTo((int) $first)) {
            return self::$tenant;
        }
        return null;
    }

    public static function switchTo(int $tenantId): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        if (!$tenant) {
            return false;
        }
        $role = Db::value('SELECT role FROM bookkeeping_memberships WHERE tenant_id = ? AND user_id = ?', [$tenantId, $user['id']]);
        if (!$role && $user['is_super_admin']) {
            $role = 'owner';
        }
        if (!$role || ($tenant['status'] !== 'active' && !$user['is_super_admin'])) {
            return false;
        }
        self::set($tenant, $role);
        $_SESSION['tenant_id'] = $tenantId;
        if ((int) ($user['last_tenant_id'] ?? 0) !== $tenantId) {
            Db::update('bookkeeping_users', ['last_tenant_id' => $tenantId], ['id' => $user['id']]);
        }
        return true;
    }

    public static function current(): array
    {
        if (!self::$tenant) {
            throw new HttpException(409, 'No company selected');
        }
        return self::$tenant;
    }

    public static function has(): bool
    {
        return self::$tenant !== null;
    }

    public static function id(): int
    {
        return (int) self::current()['id'];
    }

    public static function role(): ?string
    {
        return self::$role;
    }

    public static function canWrite(): bool
    {
        return in_array(self::$role, ['owner', 'bookkeeper'], true);
    }

    public static function isOwner(): bool
    {
        return self::$role === 'owner';
    }

    public static function requireWrite(): void
    {
        self::current();
        if (!self::canWrite()) {
            throw new HttpException(403, 'Read-only access');
        }
    }

    public static function requireOwner(): void
    {
        self::current();
        if (!self::isOwner()) {
            throw new HttpException(403, 'Owner access required');
        }
    }

    /** Refresh the cached tenant row after company settings change. */
    public static function reload(): void
    {
        if (self::$tenant) {
            self::$tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [self::$tenant['id']]);
        }
    }
}
