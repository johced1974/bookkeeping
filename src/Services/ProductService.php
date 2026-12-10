<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Money;
use App\Core\ValidationException;

/** Products and services that can be put on invoices: name, unit, price (excl. VAT), VAT rate and sales account. */
final class ProductService
{
    public const VAT_RATES = [25, 12, 6, 0];
    public const UNITS = ['st', 'tim', 'dag', 'mån', 'km', 'kg', 'm', 'm2', 'paket', 'år'];

    public static function all(int $tenantId, bool $activeOnly = false): array
    {
        return Db::all('SELECT * FROM bookkeeping_products WHERE tenant_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY name', [$tenantId]);
    }

    public static function find(int $tenantId, int $id): ?array
    {
        return Db::one('SELECT * FROM bookkeeping_products WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
    }

    /** Default sales account for a VAT rate (BAS 3001–3004). */
    public static function defaultAccount(int $vatRate): int
    {
        return [25 => 3001, 12 => 3002, 6 => 3003, 0 => 3004][$vatRate] ?? 3001;
    }

    public static function save(int $tenantId, array $in): int
    {
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 191);
        if ($name === '') {
            throw new ValidationException('inv.error_name_required');
        }
        $rate = (int) ($in['vat_rate'] ?? 25);
        if (!in_array($rate, self::VAT_RATES, true)) {
            throw new ValidationException('inv.error_vat_rate');
        }
        $account = trim((string) ($in['account_number'] ?? ''));
        if ($account !== '') {
            if (!ctype_digit($account) || !Db::value('SELECT 1 FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tenantId, (int) $account])) {
                throw new ValidationException('error.unknown_account', ['account' => $account, 'row' => 1]);
            }
        }
        $data = [
            'sku' => mb_substr(trim((string) ($in['sku'] ?? '')), 0, 50),
            'name' => $name,
            'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 500),
            'unit' => mb_substr(trim((string) ($in['unit'] ?? 'st')), 0, 20) ?: 'st',
            'price_ore' => Money::parse($in['price'] ?? '') ?? 0,
            'vat_rate' => $rate,
            'kind' => ($in['kind'] ?? 'service') === 'goods' ? 'goods' : 'service',
            'account_number' => $account === '' ? null : (int) $account,
            'is_active' => empty($in['id']) || !empty($in['is_active']) ? 1 : 0,
        ];
        $id = (int) ($in['id'] ?? 0);
        if ($id) {
            $before = self::find($tenantId, $id);
            if (!$before) {
                throw new \App\Core\HttpException(404);
            }
            Db::update('bookkeeping_products', $data, ['id' => $id, 'tenant_id' => $tenantId]);
            Audit::log($tenantId, 'product', $id, 'updated', $before, $data);
            return $id;
        }
        $id = Db::insert('bookkeeping_products', $data + ['tenant_id' => $tenantId]);
        Audit::log($tenantId, 'product', $id, 'created', null, $data);
        return $id;
    }
}
