<?php

namespace App\Services\Distribution;

/**
 * Volumes in m3, kept to 3 decimals as strings and handled with bcmath only (never floats). The only place a typed volume is
 * read (thousands separators allowed) and a stored one is shown (thousands separators, 2 decimals, half up). Arithmetic on
 * volumes is SivService's; this class only parses, normalises, compares and formats.
 */
final class Volume
{
    public const SCALE = 3;

    /** decimal(15,3): at most 12 digits before the point. */
    public const MAX_INTEGER_DIGITS = 12;

    public const INPUT_HINT = 'Enter the meter reading in m3, for example 3,747,241.44 (no more than 3 decimal places).';

    /**
     * A typed volume as a normalised "1234567.890" string, or null when it is not a valid one. Accepts "3,747,241.44",
     * "3747241.44", "3 747 241.44". Refuses negatives, more than 3 decimals (never rounded silently) and misplaced commas.
     */
    public static function parse(mixed $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $text = trim(str_replace(["\u{00A0}", "\u{202F}", ' '], '', (string) $input));

        if ($text === '') {
            return null;
        }

        if (str_contains($text, ',') && ! preg_match('/^\d{1,3}(,\d{3})+(\.\d*)?$/', $text)) {
            return null;
        }

        $text = str_replace(',', '', $text);

        if (! preg_match('/^(\d+)(?:\.(\d*))?$/', $text, $parts)) {
            return null;
        }

        $integer = ltrim($parts[1], '0') ?: '0';
        $fraction = $parts[2] ?? '';

        if (strlen($integer) > self::MAX_INTEGER_DIGITS || strlen($fraction) > self::SCALE) {
            return null;
        }

        return $integer.'.'.str_pad($fraction, self::SCALE, '0');
    }

    /** A stored (or already normalised) value at scale 3. */
    public static function normalise(string|int|null $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', self::SCALE);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }

    /** "3936523.852" -> "3,936,523.85" (half up, thousands separators). Null/blank shows as an empty string. */
    public static function format(string|int|null $value, int $decimals = 2): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $value = self::normalise($value);
        $negative = bccomp($value, '0', self::SCALE) < 0;
        $absolute = $negative ? bcmul($value, '-1', self::SCALE) : $value;

        // Half up on the absolute value, then cut to the wanted scale.
        $rounded = bcadd($absolute, '0.'.str_repeat('0', $decimals).'5', $decimals + 1);
        $rounded = bcadd($rounded, '0', $decimals);

        [$integer, $fraction] = array_pad(explode('.', $rounded, 2), 2, '');
        $integer = strrev(implode(',', str_split(strrev($integer), 3)));

        return ($negative && bccomp($rounded, '0', $decimals) !== 0 ? '-' : '').$integer.($decimals > 0 ? '.'.$fraction : '');
    }
}
