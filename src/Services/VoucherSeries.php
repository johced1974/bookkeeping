<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Money;

/**
 * Fortnox-style voucher series: each kind of transaction has its own gapless numbering.
 *   A manual/regular, B kundfakturor, C kundinbetalningar, D leverantörsfakturor, E leverantörsbetalningar.
 */
final class VoucherSeries
{
    public const MANUAL = 'A';
    public const CUSTOMER_INVOICE = 'B';
    public const CUSTOMER_PAYMENT = 'C';
    public const SUPPLIER_INVOICE = 'D';
    public const SUPPLIER_PAYMENT = 'E';

    public const DEFAULTS = [
        'A' => 'Verifikationer',
        'B' => 'Kundfakturor',
        'C' => 'Kundinbetalningar',
        'D' => 'Leverantörsfakturor',
        'E' => 'Leverantörsbetalningar',
    ];

    /** Give a company the standard series A–E (existing ones are kept as they are). */
    public static function ensureDefaults(int $tenantId): void
    {
        foreach (self::DEFAULTS as $code => $name) {
            Db::run('INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) VALUES (?, ?, ?)', [$tenantId, $code, $name]);
        }
    }

    /** $code if the company has that series, else A (e.g. a company whose series were set up by hand). */
    public static function pick(int $tenantId, string $code): string
    {
        return Db::value('SELECT 1 FROM bookkeeping_voucher_series WHERE tenant_id = ? AND code = ?', [$tenantId, $code]) ? $code : self::MANUAL;
    }

    /**
     * The series a voucher belongs in, judged from its rows ([account, debit, credit] as in VoucherService input):
     * supplier debt paid from bank/cash → E, supplier debt without bank → D, receivable paid to bank → C,
     * receivable against sales → B, anything else → A. Mirrored in assets/app.js (suggestSeries).
     */
    public static function classify(array $rows): string
    {
        $has = ['bank' => false, 'sup_d' => false, 'sup_c' => false, 'rec_d' => false, 'rec_c' => false, 'sales_c' => false];
        foreach ($rows as $r) {
            $acc = (int) ($r['account'] ?? 0);
            $d = Money::parse((string) ($r['debit'] ?? '')) ?? 0;
            $c = Money::parse((string) ($r['credit'] ?? '')) ?? 0;
            $debit = $d - $c > 0;
            $credit = $c - $d > 0;
            if ($acc >= 1900 && $acc <= 1989) {
                $has['bank'] = $has['bank'] || $debit || $credit;
            } elseif ($acc >= 2440 && $acc <= 2449) {
                $has['sup_d'] = $has['sup_d'] || $debit;
                $has['sup_c'] = $has['sup_c'] || $credit;
            } elseif ($acc >= 1510 && $acc <= 1519) {
                $has['rec_d'] = $has['rec_d'] || $debit;
                $has['rec_c'] = $has['rec_c'] || $credit;
            } elseif ($acc >= 3000 && $acc <= 3799) {
                $has['sales_c'] = $has['sales_c'] || $credit;
            }
        }
        if ($has['bank'] && $has['sup_d']) {
            return self::SUPPLIER_PAYMENT;
        }
        if ($has['sup_c'] && !$has['bank']) {
            return self::SUPPLIER_INVOICE;
        }
        if ($has['bank'] && $has['rec_c']) {
            return self::CUSTOMER_PAYMENT;
        }
        if ($has['rec_d'] && $has['sales_c'] && !$has['bank']) {
            return self::CUSTOMER_INVOICE;
        }
        return self::MANUAL;
    }
}
