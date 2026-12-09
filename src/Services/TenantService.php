<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;

final class TenantService
{
    public const LEGAL_FORMS = ['AB', 'EF', 'HB', 'KB', 'EK', 'IF', 'OTHER'];
    public const FIELDS = ['name', 'org_nr', 'legal_form', 'vat_number', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'email', 'phone', 'website', 'contact_person', 'bankgiro', 'plusgiro', 'iban', 'bic', 'sni_code', 'f_skatt', 'vat_registered', 'vat_period', 'accounting_method', 'accounting_standard', 'fiscal_year_start_month'];

    /** Validate and normalize company info. */
    public static function validate(array $in): array
    {
        $d = [];
        foreach (self::FIELDS as $f) {
            $d[$f] = is_scalar($in[$f] ?? null) ? trim((string) $in[$f]) : '';
        }
        if (($d['name'] ?? '') === '') {
            throw new ValidationException('error.company_name');
        }
        $d['is_test'] = empty($in['is_test']) ? 0 : 1;
        $org = OrgNr::normalize((string) $d['org_nr']);
        if (!$org && !($d['is_test'] && trim((string) $d['org_nr']) === '')) {
            throw new ValidationException('error.org_nr');
        }
        $d['org_nr'] = $org ?: '';
        $d['legal_form'] = in_array($d['legal_form'], self::LEGAL_FORMS, true) ? $d['legal_form'] : 'AB';
        $d['f_skatt'] = empty($in['f_skatt']) ? 0 : 1;
        $d['vat_registered'] = empty($in['vat_registered']) ? 0 : 1;
        $d['vat_number'] = strtoupper(preg_replace('/\s/', '', (string) $d['vat_number']));
        if ($d['vat_number'] === '' && $d['vat_registered'] && $org) {
            $d['vat_number'] = OrgNr::vatNumber($org);
        }
        $d['vat_period'] = in_array($d['vat_period'], ['month', 'quarter', 'year'], true) ? $d['vat_period'] : 'quarter';
        $d['accounting_method'] = in_array($d['accounting_method'], ['invoice', 'cash'], true) ? $d['accounting_method'] : 'invoice';
        $d['accounting_standard'] = in_array($d['accounting_standard'], ['K1', 'K2', 'K3'], true) ? $d['accounting_standard'] : 'K2';
        $d['fiscal_year_start_month'] = max(1, min(12, (int) ($d['fiscal_year_start_month'] ?: 1)));
        $d['country'] = strtoupper(substr((string) ($d['country'] ?: 'SE'), 0, 2));
        if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException('error.email');
        }
        foreach ($d as $k => $v) {
            if (is_string($v)) {
                $d[$k] = mb_substr($v, 0, 191);
            }
        }
        return $d;
    }

    /**
     * Create a company with the BAS chart of accounts, voucher series A,
     * a first fiscal year and the given user as owner.
     */
    public static function create(array $input, ?int $ownerUserId, ?int $firstYear = null, ?int $clientId = null): int
    {
        $data = self::validate($input);
        return Db::transaction(function () use ($data, $ownerUserId, $firstYear, $clientId) {
            $id = Db::insert('bookkeeping_tenants', $data + ['client_id' => $clientId]);
            AccountService::importBas($id);
            Db::insert('bookkeeping_voucher_series', ['tenant_id' => $id, 'code' => 'A', 'name' => 'Verifikationer']);
            if ($ownerUserId) {
                Db::insert('bookkeeping_memberships', ['tenant_id' => $id, 'user_id' => $ownerUserId, 'role' => 'owner']);
            }
            $m = $data['fiscal_year_start_month'];
            $y = $firstYear ?? (int) date('Y');
            if (!$firstYear && (int) date('n') < $m) {
                $y--;
            }
            $start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m));
            FiscalYearService::create($id, $start->format('Y-m-d'), $start->modify('+12 months -1 day')->format('Y-m-d'));
            Audit::log($id, 'tenant', $id, 'created', null, $data);
            return $id;
        });
    }

    public static function update(int $tenantId, array $input): void
    {
        $before = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $data = self::validate($input);
        // A real company can never be turned into a test company (test companies can be deleted).
        if (!(int) $before['is_test']) {
            $data['is_test'] = 0;
        }
        Db::update('bookkeeping_tenants', $data, ['id' => $tenantId]);
        Audit::log($tenantId, 'tenant', $tenantId, 'updated', $before, $data);
    }

    /** Permanently delete a test company with all its data and attachment files. Real companies are refused. */
    public static function deleteTest(int $tenantId): void
    {
        $t = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        if (!$t || !(int) $t['is_test']) {
            throw new ValidationException('company.delete_only_test');
        }
        $files = Db::all('SELECT DISTINCT storage_path FROM bookkeeping_attachments WHERE tenant_id = ?', [$tenantId]);
        Db::transaction(function () use ($tenantId, $t) {
            Db::run('DELETE FROM bookkeeping_vouchers WHERE tenant_id = ?', [$tenantId]);
            Db::run('DELETE FROM bookkeeping_opening_balances WHERE tenant_id = ?', [$tenantId]);
            Db::run('UPDATE bookkeeping_users SET last_tenant_id = NULL WHERE last_tenant_id = ?', [$tenantId]);
            Db::run('DELETE FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
            Db::run('DELETE FROM bookkeeping_audit_log WHERE tenant_id = ?', [$tenantId]);
            Audit::log(null, 'tenant', $tenantId, 'test_deleted', ['name' => $t['name'], 'client_id' => $t['client_id']], null);
        });
        foreach ($files as $f) {
            if (!Db::value('SELECT COUNT(*) FROM bookkeeping_attachments WHERE storage_path = ?', [$f['storage_path']])) {
                @unlink(AttachmentService::dir() . '/' . $f['storage_path']);
            }
        }
    }

    public static function members(int $tenantId): array
    {
        return Db::all(
            'SELECT m.*, u.name, u.email, u.last_login_at FROM bookkeeping_memberships m LEFT JOIN bookkeeping_users u ON u.id = m.user_id
             WHERE m.tenant_id = ? ORDER BY m.role, u.name, m.invited_email',
            [$tenantId]
        );
    }

    /** Invite by e-mail: links immediately if the user exists, otherwise when they first sign in. */
    public static function invite(int $tenantId, string $email, string $role): void
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException('error.email');
        }
        if (!in_array($role, \App\Core\Tenant::ROLES, true)) {
            throw new ValidationException('error.role');
        }
        $user = Db::one('SELECT id FROM bookkeeping_users WHERE email = ?', [$email]);
        if ($user) {
            if (Db::value('SELECT 1 FROM bookkeeping_memberships WHERE tenant_id = ? AND user_id = ?', [$tenantId, $user['id']])) {
                throw new ValidationException('error.already_member');
            }
            Db::insert('bookkeeping_memberships', ['tenant_id' => $tenantId, 'user_id' => $user['id'], 'role' => $role]);
        } else {
            if (Db::value('SELECT 1 FROM bookkeeping_memberships WHERE tenant_id = ? AND user_id IS NULL AND invited_email = ?', [$tenantId, $email])) {
                throw new ValidationException('error.already_member');
            }
            Db::insert('bookkeeping_memberships', ['tenant_id' => $tenantId, 'invited_email' => $email, 'role' => $role]);
        }
        Audit::log($tenantId, 'membership', null, 'invited', null, ['email' => $email, 'role' => $role]);
    }

    public static function setRole(int $tenantId, int $membershipId, string $role): void
    {
        if (!in_array($role, \App\Core\Tenant::ROLES, true)) {
            throw new ValidationException('error.role');
        }
        $m = Db::one('SELECT * FROM bookkeeping_memberships WHERE id = ? AND tenant_id = ?', [$membershipId, $tenantId]);
        if (!$m) {
            throw new ValidationException('error.not_found');
        }
        if ($m['role'] === 'owner' && $role !== 'owner') {
            self::assertAnotherOwner($tenantId, $membershipId);
        }
        Db::update('bookkeeping_memberships', ['role' => $role], ['id' => $membershipId]);
        Audit::log($tenantId, 'membership', $membershipId, 'role_changed', ['role' => $m['role']], ['role' => $role]);
    }

    public static function removeMember(int $tenantId, int $membershipId): void
    {
        $m = Db::one('SELECT * FROM bookkeeping_memberships WHERE id = ? AND tenant_id = ?', [$membershipId, $tenantId]);
        if (!$m) {
            throw new ValidationException('error.not_found');
        }
        if ($m['role'] === 'owner') {
            self::assertAnotherOwner($tenantId, $membershipId);
        }
        Db::run('DELETE FROM bookkeeping_memberships WHERE id = ?', [$membershipId]);
        Audit::log($tenantId, 'membership', $membershipId, 'removed', $m, null);
    }

    private static function assertAnotherOwner(int $tenantId, int $exceptId): void
    {
        $others = Db::value('SELECT COUNT(*) FROM bookkeeping_memberships WHERE tenant_id = ? AND role = \'owner\' AND user_id IS NOT NULL AND id <> ?', [$tenantId, $exceptId]);
        if (!$others) {
            throw new ValidationException('error.last_owner');
        }
    }
}
