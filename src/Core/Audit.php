<?php
declare(strict_types=1);

namespace App\Core;

/** Append-only audit trail. Never updated or deleted by the application. */
final class Audit
{
    public static function log(?int $tenantId, string $entity, ?int $entityId, string $action, mixed $before = null, mixed $after = null): void
    {
        Db::insert('bookkeeping_audit_log', [
            'tenant_id' => $tenantId,
            'user_id' => Auth::id(),
            'entity' => $entity,
            'entity_id' => $entityId,
            'action' => $action,
            'before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after_json' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45),
        ]);
    }
}
