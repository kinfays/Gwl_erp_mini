<?php

namespace App\Services\Commercial;

/**
 * Commercial keeps money as integer pesewas. This is the ONLY place a cedi amount (from the billing file or typed by a person)
 * becomes pesewas, and the only place pesewas are shown, so a rounding rule cannot differ between screens. bcmath throughout,
 * never floats (a float is accepted only as it arrives from a spreadsheet cell, and is read back as its decimal text).
 */
class Money
{
    /**
     * A file amount ("187,334.43", "-12.5", 3.4567, "") -> pesewas, rounded half away from zero. Blank is 0. Null when the
     * value is not a number at all (the caller reports it).
     */
    public static function fromFile(mixed $value): ?int
    {
        $decimal = Decimal::of($value);

        return $decimal === null ? null : (int) Decimal::round(bcmul($decimal, '100', 6), 0);
    }

    /**
     * A typed amount (a target): "1,234,567.50" or "1234567.5" -> pesewas. Null for blank, negative, not a number, misplaced
     * thousands separators ("5,7,1") or more than two decimals (a fraction of a pesewa is a typing mistake, not something to
     * round). Zero comes back as 0: whether zero is allowed is the caller's rule.
     */
    public static function fromTyped(mixed $cedis): ?int
    {
        if ($cedis === null || is_bool($cedis)) {
            return null;
        }

        $text = Decimal::typed($cedis, 2, 13);

        if ($text === null) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '0');

        return ((int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** 1234567 -> "12,345.67" (no currency sign: screens say GH¢ in the label). Null stays blank. */
    public static function format(?int $pesewas, int $decimals = 2): string
    {
        if ($pesewas === null) {
            return '';
        }

        $cedis = bcdiv((string) $pesewas, '100', 2);

        return Decimal::format($cedis, $decimals);
    }

    /** "GH¢ 12,345.67". */
    public static function cedis(?int $pesewas, int $decimals = 2): string
    {
        return $pesewas === null ? '' : 'GH¢ '.self::format($pesewas, $decimals);
    }

    /** For an Excel number cell (every xlsx number is a double; the exact pesewas stay in the database). */
    public static function cell(?int $pesewas): float|string
    {
        return $pesewas === null ? '' : (float) bcdiv((string) $pesewas, '100', 2);
    }

    /** 250000 -> "2500.00" for an input box (no thousands separator). */
    public static function input(?int $pesewas): string
    {
        return $pesewas === null ? '' : bcdiv((string) $pesewas, '100', 2);
    }
}
