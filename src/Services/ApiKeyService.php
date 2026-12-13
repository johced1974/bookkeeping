<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\ValidationException;

/** Per-company API keys. Only a SHA-256 hash is stored; the key is shown once at creation. */
final class ApiKeyService
{
    /** @return array{id:int, key:string} */
    public static function create(int $tenantId, string $name, bool $allowPost, string $series = 'A', bool $allowInvoices = false, string $webhookUrl = ''): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new ValidationException('api.name_required');
        }
        if (!Db::value('SELECT 1 FROM bookkeeping_voucher_series WHERE tenant_id = ? AND code = ?', [$tenantId, $series])) {
            throw new ValidationException('error.invalid_series');
        }
        $webhookUrl = WebhookService::validateUrl($webhookUrl);
        $key = 'bk_' . bin2hex(random_bytes(24));
        $id = Db::insert('bookkeeping_api_keys', [
            'tenant_id' => $tenantId,
            'name' => mb_substr($name, 0, 100),
            'key_prefix' => substr($key, 0, 11),
            'key_hash' => hash('sha256', $key),
            'allow_post' => $allowPost ? 1 : 0,
            'allow_invoices' => $allowInvoices ? 1 : 0,
            'webhook_url' => $webhookUrl !== '' ? $webhookUrl : null,
            'default_series' => $series,
            'created_by' => Auth::id(),
        ]);
        Audit::log($tenantId, 'api_key', $id, 'created', null, ['name' => $name, 'allow_post' => $allowPost, 'allow_invoices' => $allowInvoices, 'webhook_url' => $webhookUrl]);
        return ['id' => $id, 'key' => $key];
    }

    public static function all(int $tenantId): array
    {
        return Db::all('SELECT * FROM bookkeeping_api_keys WHERE tenant_id = ? ORDER BY revoked_at IS NOT NULL, created_at DESC', [$tenantId]);
    }

    public static function revoke(int $tenantId, int $id): void
    {
        Db::run('UPDATE bookkeeping_api_keys SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ? AND revoked_at IS NULL', [$id, $tenantId]);
        Audit::log($tenantId, 'api_key', $id, 'revoked');
    }

    /** Resolve a bearer key to its (active) key row joined with an active tenant. */
    public static function authenticate(string $key): ?array
    {
        if (!preg_match('/^bk_[0-9a-f]{48}$/', $key)) {
            return null;
        }
        $row = Db::one(
            'SELECT k.* FROM bookkeeping_api_keys k JOIN bookkeeping_tenants t ON t.id = k.tenant_id
             WHERE k.key_hash = ? AND k.revoked_at IS NULL AND t.status = \'active\'',
            [hash('sha256', $key)]
        );
        if ($row) {
            Db::run('UPDATE bookkeeping_api_keys SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        }
        return $row;
    }
}
