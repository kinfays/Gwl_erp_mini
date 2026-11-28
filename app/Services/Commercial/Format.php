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

    /** "GH¢ 103 per GH¢ 100 billed" (short) for a ratio; "-" when nothing was billed. */
    public static function ratio(?float $ratio): string
    {
        return $ratio === null ? '-' : 'GH¢ '.number_format($ratio * 100, 0).' per 100';
    }

    public static function count(?int $value): string
    {
        return $value === null ? '-' : number_format($value);
    }
}
