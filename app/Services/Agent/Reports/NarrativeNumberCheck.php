<?php

namespace App\Services\Agent\Reports;

/**
 * Warns when the model's text in a report mentions a number that is in none of the report's slots (docs/24-agent-platform.md,
 * Reports): the figures of a report come from the slots, which the server fills in, so a number typed into the text that is
 * not among them was worked out or remembered by the model. A warning only (shown on the preview and given back to the model
 * so it can correct the text); never a block. Small whole numbers (below 100: "3 months", "top 10") and years are not checked.
 */
class NarrativeNumberCheck
{
    public const MAX_WARNINGS = 10;

    protected const NUMBER = '/(?<![\d.,])\d{1,3}(?:,\d{3})+(?:\.\d+)?(?![\d,])|(?<![\d.,])\d+(?:\.\d+)?(?!\d)/';

    /**
     * @param  list<string>  $texts  the model's text of the report
     * @param  list<array>  $blocks  the resolved slot blocks
     * @return list<string>
     */
    public function warnings(array $texts, array $blocks): array
    {
        $known = [];

        foreach ($blocks as $block) {
            array_walk_recursive($block, function ($value) use (&$known) {
                if (is_string($value)) {
                    foreach (self::numbers($value) as $number) {
                        $known[$number] = true;
                    }
                }
            });
        }

        $warnings = [];

        foreach ($texts as $text) {
            preg_match_all(self::NUMBER, $text, $matches);

            foreach ($matches[0] as $raw) {
                $number = self::normalise($raw);

                if (self::ignored($number) || isset($known[$number])) {
                    continue;
                }

                $warnings[$raw] = '"'.$raw.'" in the text is not a figure of this report\'s key figures, tables or charts.';
            }
        }

        return array_slice(array_values($warnings), 0, self::MAX_WARNINGS);
    }

    /** @return list<string> */
    protected static function numbers(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $matches);

        return array_map(self::normalise(...), $matches[0]);
    }

    /** "12,345.50" -> "12345.5", "007" -> "7", "0.50" -> "0.5". */
    protected static function normalise(string $raw): string
    {
        $number = str_replace(',', '', $raw);

        if (str_contains($number, '.')) {
            $number = rtrim(rtrim($number, '0'), '.');
        }

        $number = ltrim($number, '0');

        return $number === '' || str_starts_with($number, '.') ? '0'.$number : $number;
    }

    protected static function ignored(string $number): bool
    {
        if (str_contains($number, '.')) {
            return false;
        }

        $value = (int) $number;

        return $value < 100 || ($value >= 1900 && $value <= 2100);
    }
}
