<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;

/** Customers (kunder) of a company, used on invoices. */
final class CustomerService
{
    public const VAT_TYPES = ['se', 'eu', 'export'];

    public static function all(int $tenantId, bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT c.*, (SELECT COALESCE(SUM(i.total_ore - i.paid_ore), 0) FROM bookkeeping_invoices i WHERE i.customer_id = c.id AND i.status = \'issued\') AS outstanding_ore
             FROM bookkeeping_customers c WHERE c.tenant_id = ?' . ($activeOnly ? ' AND c.is_active = 1' : '') . ' ORDER BY c.name',
            [$tenantId]
        );
    }

    public static function find(int $tenantId, int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_customers WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
    }

    /** Multi-line postal address as printed on the invoice. */
    public static function address(array $c): string
    {
        $lines = [$c['address_line1'] ?? '', $c['address_line2'] ?? '', trim(($c['postal_code'] ?? '') . ' ' . ($c['city'] ?? ''))];
        if (($c['country'] ?? 'SE') !== 'SE') {
            $lines[] = (string) $c['country'];
        }
        return implode("\n", array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '')));
    }

    public static function save(int $tenantId, array $in): int
    {
        $s = fn (string $k, int $max = 191) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $data = [
            'name' => $s('name'),
            'org_nr' => $s('org_nr', 20),
            'vat_number' => strtoupper(str_replace(' ', '', $s('vat_number', 20))),
            'email' => $s('email'),
            'phone' => $s('phone', 50),
            'address_line1' => $s('address_line1'),
            'address_line2' => $s('address_line2'),
            'postal_code' => $s('postal_code', 20),
            'city' => $s('city', 100),
            'country' => strtoupper(substr($s('country', 2) ?: 'SE', 0, 2)),
            'vat_type' => in_array($in['vat_type'] ?? 'se', self::VAT_TYPES, true) ? ($in['vat_type'] ?? 'se') : 'se',
            'language' => ($in['language'] ?? 'sv') === 'en' ? 'en' : 'sv',
            'attach_pdf' => !empty($in['attach_pdf']) ? 1 : 0,
            'payment_terms' => max(0, min(365, (int) ($in['payment_terms'] ?? 30))),
            'their_reference' => $s('their_reference'),
            'notes' => $s('notes', 1000),
            'is_active' => empty($in['id']) || !empty($in['is_active']) ? 1 : 0,
        ];
        if ($data['name'] === '') {
            throw new ValidationException('inv.error_name_required');
        }
        if ($data['email'] !== '') {
            foreach (self::emails($data['email']) as $e) {
                if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
                    throw new ValidationException('error.email');
                }
            }
        }
        if ($data['vat_type'] === 'eu' && $data['vat_number'] === '') {
            throw new ValidationException('inv.error_eu_vat_number');
        }
        $id = (int) ($in['id'] ?? 0);
        if ($id) {
            $before = self::find($tenantId, $id);
            if (!$before) {
                throw new \App\Core\HttpException(404);
            }
            Db::update('bookkeeping_customers', $data, ['id' => $id, 'tenant_id' => $tenantId]);
            Audit::log($tenantId, 'customer', $id, 'updated', $before, $data);
            return $id;
        }
        $no = (int) Db::value('SELECT COALESCE(MAX(customer_no), 0) + 1 FROM bookkeeping_customers WHERE tenant_id = ?', [$tenantId]);
        $id = Db::insert('bookkeeping_customers', $data + ['tenant_id' => $tenantId, 'customer_no' => $no]);
        Audit::log($tenantId, 'customer', $id, 'created', null, $data);
        return $id;
    }

    /** Split "a@x.se, b@y.se" into addresses. */
    public static function emails(string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $list) ?: [])));
    }
}
