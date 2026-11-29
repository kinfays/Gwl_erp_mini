<?php

namespace App\Services\Commercial;

/**
 * Exact decimal text for Commercial (bcmath; never floats). A spreadsheet hands numbers over as PHP floats or ints; they are
 * turned back into their shortest decimal text here (an xlsx stores at most 17 significant digits), so 187334.43 stays
 * "187334.43", not 187334.42999999999.
 */
class Decimal
{
    /** A cell value -> decimal text, "" / null -> "0", anything not a number -> null. */
    public static function of(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            $text = rtrim(rtrim(sprintf('%.10F', (float) sprintf('%.15G', $value)), '0'), '.');

            return $text === '' || $text === '-' || $text === '-0' ? '0' : $text;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = str_replace([',', ' ', "\u{00A0}"], '', trim($value));

        // Accounting negatives "(12.50)".
        if (preg_match('/^\((.+)\)$/', $text, $m)) {
            $text = '-'.$m[1];
        }

        if ($text === '' || $text === '-') {
            return '0';
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $text) ? $text : null;
    }

    /**
     * A number a person typed -> plain decimal text without separators, or null. Accepts "57104.48", "57,104.48" and
     * "57 104.48" (separators only between groups of three), at most $decimals decimals and $digits whole digits. Never
     * negative, never a formula or a word.
     */
    public static function typed(mixed $value, int $decimals, int $digits): ?string
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return null;
        }

        $text = str_replace("\u{00A0}", ' ', trim((string) $value));
        $fraction = $decimals > 0 ? '(\.\d{1,'.$decimals.'})?' : '';

        if (! preg_match('/^(\d+|\d{1,3}([, ]\d{3})+)'.$fraction.'$/', $text)) {
            return null;
        }

        $plain = str_replace([',', ' '], '', $text);
        $whole = ltrim(explode('.', $plain, 2)[0], '0');

        return strlen($whole) > $digits ? null : $plain;
    }

    /** Rounds half away from zero to $scale decimals. */
    public static function round(string $value, int $scale): string
    {
        $offset = '0.'.str_repeat('0', $scale).'5';
        $rounded = str_starts_with($value, '-') ? bcsub($value, $offset, $scale) : bcadd($value, $offset, $scale);

        return $rounded === '-'.bcadd('0', '0', $scale) ? bcadd('0', '0', $scale) : $rounded;
    }

    /** "1234567.891" -> "1,234,567.89" (half away from zero). */
    public static function format(string $value, int $decimals = 2): string
    {
        $rounded = self::round($value, $decimals);
        $negative = str_starts_with($rounded, '-');
        $rounded = ltrim($rounded, '-');
        [$whole, $fraction] = array_pad(explode('.', $rounded, 2), 2, '');
        $whole = strrev(implode(',', str_split(strrev($whole), 3)));

        return ($negative ? '-' : '').$whole.($decimals > 0 ? '.'.str_pad($fraction, $decimals, '0') : '');
    }

    /** a / b as a decimal string, or null on a zero (or missing) denominator. */
    public static function ratio(string|int|null $a, string|int|null $b, int $scale = 6): ?string
    {
        if ($a === null || $b === null || bccomp((string) $b, '0', 6) === 0) {
            return null;
        }

        return bcdiv((string) $a, (string) $b, $scale);
    }

    /** |a - b| <= tolerance. */
    public static function within(string $a, string $b, string $tolerance = '0.01'): bool
    {
        $difference = bcsub($a, $b, 6);

        return bccomp(ltrim($difference, '-'), $tolerance, 6) <= 0;
    }
}
