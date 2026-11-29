<?php

namespace App\Services\Commercial;

/**
 * Commercial volumes (Sales, the `Consume` column) in cubic metres: `decimal(15,3)` strings handled with bcmath at scale 3,
 * never floats. The only place a file or typed volume is turned into that text and a stored one is shown.
 */
class Volume
{
    /** A file value -> "1234.500" (half away from zero to 3 decimals); null when not a number. */
    public static function fromFile(mixed $value): ?string
    {
        $decimal = Decimal::of($value);

        return $decimal === null ? null : Decimal::round($decimal, 3);
    }

    /** Any stored value (string from MySQL, float from SQLite, null) -> "1234.500". */
    public static function normalise(mixed $value): string
    {
        return self::fromFile($value) ?? '0.000';
    }

    /** A typed target "1,234,567.5" -> "1234567.500"; null for blank, negative, not a number or more than 3 decimals. */
    public static function fromTyped(mixed $value): ?string
    {
        if ($value === null || is_bool($value)) {
            return null;
        }

        $text = Decimal::typed($value, 3, 12);

        return $text === null ? null : bcadd($text, '0', 3);
    }

    public static function add(mixed $a, mixed $b): string
    {
        return bcadd(self::normalise($a), self::normalise($b), 3);
    }

    /** @param iterable<mixed> $values */
    public static function sum(iterable $values): string
    {
        $total = '0.000';

        foreach ($values as $value) {
            $total = bcadd($total, self::normalise($value), 3);
        }

        return $total;
    }

    public static function format(mixed $value, int $decimals = 2): string
    {
        return $value === null ? '' : Decimal::format(self::normalise($value), $decimals);
    }

    /** For an Excel number cell; the exact value stays in the database. */
    public static function cell(mixed $value): float|string
    {
        return $value === null ? '' : (float) self::normalise($value);
    }

    /** For a target input box: thousands separators, trailing zeros dropped ("57104.480" -> "57,104.48"). */
    public static function typedText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = Decimal::format(self::normalise($value), 3);

        return rtrim(rtrim($text, '0'), '.');
    }

    /** For an input box (no thousands separator, trailing zeros dropped). */
    public static function input(?string $value): string
    {
        return $value === null ? '' : rtrim(rtrim(self::normalise($value), '0'), '.');
    }
}
