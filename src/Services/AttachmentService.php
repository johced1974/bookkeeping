<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\ValidationException;

/** Receipts and invoices attached to verifikat. Stored outside the public folder. */
final class AttachmentService
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/gif' => 'gif',
    ];

    public static function dir(): string
    {
        return rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/attachments';
    }

    public static function store(int $tenantId, int $voucherId, string $tmpPath, string $originalName): int
    {
        if (!Db::value('SELECT 1 FROM bookkeeping_vouchers WHERE id = ? AND tenant_id = ?', [$voucherId, $tenantId])) {
            throw new HttpException(404);
        }
        $size = filesize($tmpPath) ?: 0;
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new ValidationException('error.attachment_size');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
        if (!isset(self::ALLOWED[$mime])) {
            throw new ValidationException('error.attachment_type');
        }
        $sha = hash_file('sha256', $tmpPath);
        $rel = $tenantId . '/' . date('Y') . '/' . $sha . '.' . self::ALLOWED[$mime];
        $abs = self::dir() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) {
            throw new \RuntimeException('Cannot create attachment directory');
        }
        if (!is_file($abs)) {
            if (is_uploaded_file($tmpPath) ? !move_uploaded_file($tmpPath, $abs) : !copy($tmpPath, $abs)) {
                throw new \RuntimeException('Cannot store attachment');
            }
        }
        $name = mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 255) ?: 'file';
        $id = Db::insert('bookkeeping_attachments', [
            'tenant_id' => $tenantId,
            'voucher_id' => $voucherId,
            'original_name' => $name,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'sha256' => $sha,
            'storage_path' => $rel,
            'uploaded_by' => Auth::id(),
        ]);
        Audit::log($tenantId, 'voucher', $voucherId, 'attachment_added', null, ['attachment_id' => $id, 'name' => $name, 'sha256' => $sha]);
        return $id;
    }

    public static function forVoucher(int $tenantId, int $voucherId): array
    {
        return Db::all('SELECT * FROM bookkeeping_attachments WHERE tenant_id = ? AND voucher_id = ? ORDER BY id', [$tenantId, $voucherId]);
    }

    public static function find(int $tenantId, int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_attachments WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
    }

    public static function path(array $att): string
    {
        return self::dir() . '/' . $att['storage_path'];
    }

    /** Attachments on posted vouchers are part of the archive (7 years) and cannot be removed. */
    public static function delete(int $tenantId, int $id): void
    {
        $att = self::find($tenantId, $id);
        if (!$att) {
            throw new HttpException(404);
        }
        $status = Db::value('SELECT status FROM bookkeeping_vouchers WHERE id = ?', [$att['voucher_id']]);
        if ($status !== 'draft') {
            throw new ValidationException('error.attachment_posted');
        }
        Db::run('DELETE FROM bookkeeping_attachments WHERE id = ?', [$id]);
        if (!Db::value('SELECT COUNT(*) FROM bookkeeping_attachments WHERE storage_path = ?', [$att['storage_path']])) {
            self::deleteFile($att['storage_path']);
        }
        Audit::log($tenantId, 'voucher', (int) $att['voucher_id'], 'attachment_removed', ['attachment_id' => $id, 'name' => $att['original_name']], null);
    }

    public static function deleteFile(string $rel): void
    {
        if (!Db::value('SELECT COUNT(*) FROM bookkeeping_attachments WHERE storage_path = ?', [$rel])) {
            @unlink(self::dir() . '/' . $rel);
        }
    }
}
