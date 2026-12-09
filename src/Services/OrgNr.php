<?php
declare(strict_types=1);

namespace App\Services;

/** Swedish organisation/personal number validation (Luhn on the last 10 digits). */
final class OrgNr
{
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/\D/', '', $input) ?? '';
        if (strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) !== 10 || !self::luhn($digits)) {
            return null;
        }
        return substr($digits, 0, 6) . '-' . substr($digits, 6);
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $n = (int) $d * ($i % 2 === 0 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }
        return $sum % 10 === 0;
    }

    /** Swedish VAT number derived from org.nr: SE + 10 digits + 01. */
    public static function vatNumber(string $orgNr): string
    {
        return 'SE' . preg_replace('/\D/', '', $orgNr) . '01';
    }
}
