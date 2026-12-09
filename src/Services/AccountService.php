<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Db;
use App\Core\I18n;
use App\Core\ValidationException;

final class AccountService
{
    /** Valid momsdeklaration boxes an account can report to. */
    public const VAT_BOXES = ['05', '06', '07', '08', '10', '11', '12', '20', '21', '22', '23', '24', '30', '31', '32', '35', '36', '37', '38', '39', '40', '41', '42', '48', '50', '60', '61', '62'];

    /** Insert the standard BAS accounts that the tenant does not already have. */
    public static function importBas(int $tenantId): int
    {
        $rows = require App::root() . '/data/bas.php';
        $n = 0;
        foreach ($rows as [$num, $sv, $en, $box]) {
            $n += Db::run(
                'INSERT IGNORE INTO bookkeeping_accounts (tenant_id, number, name_sv, name_en, vat_box) VALUES (?,?,?,?,?)',
                [$tenantId, $num, $sv, $en, $box]
            )->rowCount();
        }
        return $n;
    }

    public static function all(int $tenantId, bool $activeOnly = false): array
    {
        return Db::all('SELECT * FROM bookkeeping_accounts WHERE tenant_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY number', [$tenantId]);
    }

    /** number => row */
    public static function map(int $tenantId): array
    {
        $m = [];
        foreach (self::all($tenantId) as $a) {
            $m[(int) $a['number']] = $a;
        }
        return $m;
    }

    public static function name(array $account): string
    {
        return I18n::locale() === 'en' && $account['name_en'] !== '' ? $account['name_en'] : $account['name_sv'];
    }

    public static function save(int $tenantId, array $data): void
    {
        $number = (int) ($data['number'] ?? 0);
        if ($number < 1000 || $number > 9999) {
            throw new ValidationException('error.account_number');
        }
        $nameSv = trim((string) ($data['name_sv'] ?? ''));
        if ($nameSv === '') {
            throw new ValidationException('error.account_name');
        }
        $box = trim((string) ($data['vat_box'] ?? ''));
        if ($box !== '' && !in_array($box, self::VAT_BOXES, true)) {
            throw new ValidationException('error.vat_box');
        }
        $row = [
            'name_sv' => mb_substr($nameSv, 0, 191),
            'name_en' => mb_substr(trim((string) ($data['name_en'] ?? '')), 0, 191),
            'vat_box' => $box === '' ? null : $box,
            'sru_code' => trim((string) ($data['sru_code'] ?? '')) ?: null,
            'is_active' => empty($data['is_active']) ? 0 : 1,
        ];
        $existing = Db::one('SELECT * FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tenantId, $number]);
        if ($existing) {
            Db::update('bookkeeping_accounts', $row, ['id' => $existing['id']]);
            Audit::log($tenantId, 'account', (int) $existing['id'], 'updated', $existing, $row);
        } else {
            $id = Db::insert('bookkeeping_accounts', $row + ['tenant_id' => $tenantId, 'number' => $number]);
            Audit::log($tenantId, 'account', $id, 'created', null, $row + ['number' => $number]);
        }
    }

    public static function isBalanceAccount(int $number): bool
    {
        return $number < 3000;
    }

    /** Ensure an account exists (used by SIE import). */
    public static function ensure(int $tenantId, int $number, string $name): void
    {
        Db::run('INSERT IGNORE INTO bookkeeping_accounts (tenant_id, number, name_sv, name_en) VALUES (?,?,?,\'\')', [$tenantId, $number, mb_substr($name !== '' ? $name : (string) $number, 0, 191)]);
    }
}
