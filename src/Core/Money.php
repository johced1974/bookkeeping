<?php
declare(strict_types=1);

namespace App\Core;

final class Money
{
    /**
     * Parse user input into öre. Accepts "1 234,50", "1234.5", "-12", "1.234,50".
     * Returns null for empty input; throws ValidationException for garbage.
     */
    public static function parse(mixed $input): ?int
    {
        if ($input === null) {
            return null;
        }
        if (is_int($input)) {
            return $input * 100;
        }
        $s = trim((string) $input);
        $s = str_replace(["\u{00A0}", "\u{202F}", ' ', "'"], '', $s);
        $s = str_replace('−', '-', $s);
        if ($s === '') {
            return null;
        }
        // If both separators exist, the last one is the decimal separator.
        $lastComma = strrpos($s, ',');
        $lastDot = strrpos($s, '.');
        if ($lastComma !== false && $lastDot !== false) {
            if ($lastComma > $lastDot) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } else {
            $s = str_replace(',', '.', $s);
        }
        if (!preg_match('/^-?\d+(\.\d{0,2})?$/', $s)) {
            throw new ValidationException('error.invalid_amount', ['value' => (string) $input]);
        }
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $ore = (int) $int * 100 + (int) str_pad($frac, 2, '0');
        return $neg ? -$ore : $ore;
    }

    public static function format(int $ore, bool $blankZero = false): string
    {
        if ($ore === 0 && $blankZero) {
            return '';
        }
        $neg = $ore < 0;
        $abs = abs($ore);
        $kr = intdiv($abs, 100);
        $o = $abs % 100;
        $sep = I18n::locale() === 'en' ? ',' : "\u{00A0}";
        $dec = I18n::locale() === 'en' ? '.' : ',';
        return ($neg ? '-' : '') . number_format($kr, 0, '', $sep) . $dec . str_pad((string) $o, 2, '0', STR_PAD_LEFT);
    }

    /** öre -> decimal string with dot, for SIE and JSON ("-1234.50"). */
    public static function toDecimal(int $ore): string
    {
        $neg = $ore < 0;
        $abs = abs($ore);
        return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
