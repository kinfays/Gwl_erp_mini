<?php

namespace App\Services\Agent\Reports;

/**
 * Draws the chart of a report block as a PNG (GD, the DejaVu Sans font that ships with Dompdf) for the Word and PowerPoint
 * files, which cannot show SVG reliably. Same two chart types as ReportChart (line, horizontal bars), drawn from the values the
 * slot gave: nothing is computed here but pixel positions. The figures are also printed as a table under every chart.
 */
class ReportChartPng
{
    public const WIDTH = 1200;

    protected const FONT = 'vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf';

    public static function png(?array $chart): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! in_array($chart['type'] ?? null, ['line', 'bars'], true)) {
            return null;
        }

        return $chart['type'] === 'line' ? self::line($chart) : self::bars($chart);
    }

    protected static function line(array $chart): ?string
    {
        $labels = array_values($chart['labels'] ?? []);
        $series = array_values($chart['series'] ?? []);
        $values = array_filter(array_merge(...array_map(fn ($s) => array_values($s['values']), $series ?: [['values' => []]])), fn ($v) => $v !== null);

        if ($labels === [] || $values === []) {
            return null;
        }

        [$w, $h, $left, $right, $top, $bottom] = [self::WIDTH, 460, 110, 20, 50, 50];
        $image = self::canvas($w, $h);
        $max = max($values) ?: 1.0;
        $plotW = $w - $left - $right;
        $plotH = $h - $top - $bottom;
        $grid = self::colour($image, '#e5e7eb');
        $ink = self::colour($image, '#1f2937');

        for ($i = 0; $i <= 4; $i++) {
            $y = (int) round($top + $plotH - $plotH * $i / 4);
            imageline($image, $left, $y, $w - $right, $y, $grid);
            self::text($image, 9, 8, $y + 4, number_format($max * $i / 4, 0), $ink);
        }

        $n = count($labels);
        $x = fn (int $i) => (int) round($left + ($n === 1 ? $plotW / 2 : $plotW * $i / ($n - 1)));

        foreach ($labels as $i => $label) {
            self::text($image, 9, $x($i) - 18, $h - $bottom + 20, (string) $label, $ink);
        }

        foreach ($series as $k => $s) {
            $colour = self::colour($image, $s['color'] ?? '#1f5fa8');
            imagesetthickness($image, 3);
            $previous = null;

            foreach (array_values($s['values']) as $i => $value) {
                $point = $value === null ? null : [$x($i), (int) round($top + $plotH - $plotH * $value / $max)];

                if ($point && $previous) {
                    imageline($image, $previous[0], $previous[1], $point[0], $point[1], $colour);
                }

                if ($point) {
                    imagefilledellipse($image, $point[0], $point[1], 8, 8, $colour);
                }

                $previous = $point;
            }

            imagesetthickness($image, 1);
            imagefilledrectangle($image, $left + $k * 260, 14, $left + $k * 260 + 18, 28, $colour);
            self::text($image, 11, $left + $k * 260 + 26, 27, (string) $s['label'], $ink);
        }

        return self::encode($image);
    }

    protected static function bars(array $chart): ?string
    {
        $rows = array_values($chart['rows'] ?? []);

        if ($rows === []) {
            return null;
        }

        [$labelW, $textW, $rowH] = [300, 190, 40];
        $w = self::WIDTH;
        $h = count($rows) * $rowH + 20;
        $image = self::canvas($w, $h);
        $max = (float) ($chart['max'] ?? 0) > 0 ? (float) $chart['max'] : 1.0;
        $barW = $w - $labelW - $textW - 20;
        $ink = self::colour($image, '#1f2937');
        $track = self::colour($image, '#eef2f7');
        $colour = self::colour($image, $chart['color'] ?? '#1f5fa8');

        foreach ($rows as $i => $row) {
            $top = 10 + $i * $rowH;
            self::text($image, 11, 6, $top + 26, mb_strimwidth((string) $row['label'], 0, 34, '…'), $ink);
            imagefilledrectangle($image, $labelW, $top + 8, $labelW + $barW, $top + $rowH - 8, $track);

            if ($row['value'] !== null && $row['value'] > 0) {
                imagefilledrectangle($image, $labelW, $top + 8, $labelW + (int) round(min(1.0, $row['value'] / $max) * $barW), $top + $rowH - 8, $colour);
            }

            self::text($image, 11, $labelW + $barW + 12, $top + 26, (string) $row['text'], $ink);
        }

        if (isset($chart['reference']) && $chart['reference'] <= $max) {
            $x = (int) round($labelW + $chart['reference'] / $max * $barW);
            imagesetthickness($image, 2);
            imageline($image, $x, 0, $x, $h, $ink);
        }

        return self::encode($image);
    }

    protected static function canvas(int $w, int $h): \GdImage
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageantialias($image, true);

        return $image;
    }

    protected static function colour(\GdImage $image, string $hex): int
    {
        $hex = ltrim($hex, '#');

        return imagecolorallocate($image, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    }

    protected static function text(\GdImage $image, int $size, int $x, int $y, string $text, int $colour): void
    {
        $font = base_path(self::FONT);

        if (is_file($font)) {
            imagettftext($image, $size, 0, $x, $y, $colour, $font, $text);
        } else {
            imagestring($image, 3, $x, $y - 12, $text, $colour);
        }
    }

    protected static function encode(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
