<?php
declare(strict_types=1);

namespace App\Services;

final class VatPeriodLabel
{
    public static function label(string $from, string $to, string $period): string
    {
        $d = new \DateTimeImmutable($from);
        $y = $d->format('Y');
        return match ($period) {
            'month' => t('month.short.' . (int) $d->format('n')) . ' ' . $y,
            'year' => substr($from, 0, 4) === substr($to, 0, 4) ? $y : "$from – $to",
            default => t('vat.quarter_short') . (intdiv((int) $d->format('n') - 1, 3) + 1) . ' ' . $y,
        };
    }
}
