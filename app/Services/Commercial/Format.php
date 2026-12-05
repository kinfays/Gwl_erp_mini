<?php

namespace App\Services\Commercial;

/**
 * How a Commercial figure is written on screen and in an export, in one place (display only: no figure is worked out here).
 * Sales are m3 (no decimals on screen, 2 in a table), billing and collection GH¢; a missing value is "-", never 0.
 */
class Format
{
    public static function kpi(string $kpi, string|int|null $value, bool $short = false): string
    {
        if ($value === null) {
            return '-';
        }

        return $kpi === 'sales'
            ? Volume::format($value, $short ? 0 : 2).' m3'
            : 'GH¢ '.Money::format((int) $value, $short ? 0 : 2);
    }

    /** A table cell without the unit (the column heading carries it). */
    public static function cell(string $kpi, string|int|null $value): string
    {
        if ($value === null) {
            return '-';
        }

        return $kpi === 'sales' ? Volume::format($value, 2) : Money::format((int) $value);
    }

    public static function percent(?float $value, int $decimals = 1): string
    {
        return $value === null ? '-' : number_format($value, $decimals).'%';
    }

    /** The collection ratio (a fraction, 1.03) as "103.0%"; "-" when nothing was billed. */
    public static function ratio(?float $ratio, int $decimals = 1): string
    {
        return $ratio === null ? '-' : number_format($ratio * 100, $decimals).'%';
    }

    /**
     * A short figure for a card (no unit: the label carries it): "6.38M", "33.1K", "512". Sales are m3, billing and collection
     * GH¢ (from pesewas), `count` a number of customers. Display only; "-" for no figure.
     */
    public static function compact(string $kpi, string|int|null $value): string
    {
        if ($value === null) {
            return '-';
        }

        $plain = match ($kpi) {
            'sales' => Volume::normalise($value),
            'count' => (string) (int) $value,
            default => bcdiv((string) (int) $value, '100', 2),
        };
        $size = ltrim($plain, '-');

        return match (true) {
            bccomp($size, '1000000', 3) >= 0 => Decimal::format(bcdiv($plain, '1000000', 6), 2).'M',
            bccomp($size, '1000', 3) >= 0 => Decimal::format(bcdiv($plain, '1000', 6), 1).'K',
            default => Decimal::format($plain, 0),
        };
    }

    /**
     * A money label printed on a bar (the Breakdown tab's charts, screen and PDF): "GH¢ 12.3M", "GH¢ 450.2K", "GH¢ 812", one
     * decimal for millions and thousands (the "GHS millions" reading of the billing reports). Display only; "-" for no figure.
     */
    public static function money1(?int $pesewas): string
    {
        if ($pesewas === null) {
            return '-';
        }

        $plain = bcdiv((string) $pesewas, '100', 2);
        $size = ltrim($plain, '-');

        return 'GH¢ '.match (true) {
            bccomp($size, '1000000', 2) >= 0 => Decimal::format(bcdiv($plain, '1000000', 6), 1).'M',
            bccomp($size, '1000', 2) >= 0 => Decimal::format(bcdiv($plain, '1000', 6), 1).'K',
            default => Decimal::format($plain, 0),
        };
    }

    public static function count(?int $value): string
    {
        return $value === null ? '-' : number_format($value);
    }
}
