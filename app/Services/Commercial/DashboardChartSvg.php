<?php

namespace App\Services\Commercial;

/**
 * Draws the Dashboard's charts for the PDF as inline SVG data URIs (Dompdf cannot run Chart.js; it draws SVG as vectors, the
 * way the H&S labels draw their QR codes). It only DRAWS numbers it is given (already worked out by DashboardService and
 * laid out by CommercialExportService): no figure, ratio or band is computed here, only positions. Literal colours (no CSS
 * variables in Dompdf), and every value is printed so the page still reads in black and white.
 */
class DashboardChartSvg
{
    public const FONT = 'DejaVu Sans, sans-serif';

    public const INK = '#1f2937';

    public const MUTED = '#6b7280';

    public const GRID = '#e5e7eb';

    /**
     * A line chart: each series [label, values (float|null per label; null = a gap), color, fill (area under it), dashed].
     *
     * @param  list<string>  $labels
     * @param  list<array{label: string, values: list<float|null>, color: string, fill?: bool, dashed?: bool}>  $series
     */
    public static function line(array $labels, array $series, int $width = 720, int $height = 230): string
    {
        $left = 48;
        $right = 12;
        $top = 12;
        $bottom = 26;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;
        $values = array_filter(array_merge(...array_map(fn ($s) => $s['values'], $series ?: [['values' => []]])), fn ($v) => $v !== null);
        $max = $values === [] ? 1.0 : max(1.0, (float) max($values));
        [$step, $topValue] = self::niceScale($max);
        $count = max(1, count($labels));
        $x = fn (int $i) => $left + ($count === 1 ? $plotW / 2 : $i * $plotW / ($count - 1));
        $y = fn (float $v) => $top + $plotH - ($v / $topValue) * $plotH;
        $svg = [];

        for ($tick = 0.0; $tick <= $topValue + 0.0001; $tick += $step) {
            $ty = round($y($tick), 2);
            $svg[] = '<line x1="'.$left.'" y1="'.$ty.'" x2="'.($width - $right).'" y2="'.$ty.'" stroke="'.self::GRID.'" stroke-width="1"/>';
            $svg[] = self::text($left - 6, $ty + 3, self::short($tick), 9, self::MUTED, 'end');
        }

        foreach ($labels as $i => $label) {
            $svg[] = self::text(round($x($i), 2), $height - 8, $label, 9, self::MUTED, 'middle');
        }

        foreach ($series as $s) {
            $segments = [];
            $current = [];

            foreach ($s['values'] as $i => $v) {
                if ($v === null) {
                    if ($current !== []) {
                        $segments[] = $current;
                    }
                    $current = [];

                    continue;
                }

                $current[] = [round($x($i), 2), round($y((float) $v), 2)];
            }

            if ($current !== []) {
                $segments[] = $current;
            }

            foreach ($segments as $points) {
                $path = implode(' ', array_map(fn ($p) => $p[0].','.$p[1], $points));

                if (! empty($s['fill']) && count($points) > 1) {
                    $base = round($y(0), 2);
                    $svg[] = '<polygon points="'.$points[0][0].','.$base.' '.$path.' '.end($points)[0].','.$base.'" fill="'.$s['color'].'" fill-opacity="0.15" stroke="none"/>';
                }

                if (count($points) === 1) {
                    $svg[] = '<circle cx="'.$points[0][0].'" cy="'.$points[0][1].'" r="3" fill="'.$s['color'].'"/>';
                } else {
                    $svg[] = '<polyline points="'.$path.'" fill="none" stroke="'.$s['color'].'" stroke-width="2"'.(! empty($s['dashed']) ? ' stroke-dasharray="6,4"' : '').'/>';
                }
            }
        }

        return self::uri($width, $height, $svg);
    }

    /**
     * A doughnut: slices [label, value (>= 0), color, text printed on the slice]; `$center` / `$caption` in the middle.
     *
     * @param  list<array{value: float, color: string, text: string}>  $slices
     */
    public static function doughnut(array $slices, string $center, string $caption, int $size = 200): string
    {
        $cx = $size / 2;
        $cy = $size / 2;
        $outer = $size / 2 - 4;
        $inner = $outer * 0.6;
        $total = array_sum(array_map(fn ($s) => max(0.0, (float) $s['value']), $slices));
        $svg = [];
        $angle = -M_PI / 2;

        if ($total <= 0) {
            $svg[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.(($outer + $inner) / 2).'" fill="none" stroke="'.self::GRID.'" stroke-width="'.($outer - $inner).'"/>';
        }

        foreach ($total > 0 ? $slices : [] as $slice) {
            $value = max(0.0, (float) $slice['value']);

            if ($value <= 0) {
                continue;
            }

            $sweep = $value / $total * 2 * M_PI;

            if ($sweep >= 2 * M_PI - 0.0001) {
                $svg[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.round(($outer + $inner) / 2, 2).'" fill="none" stroke="'.$slice['color'].'" stroke-width="'.round($outer - $inner, 2).'"/>';
            } else {
                $end = $angle + $sweep;
                $large = $sweep > M_PI ? 1 : 0;
                $p = fn (float $r, float $a) => round($cx + $r * cos($a), 2).' '.round($cy + $r * sin($a), 2);
                $svg[] = '<path d="M '.$p($outer, $angle).' A '.$outer.' '.$outer.' 0 '.$large.' 1 '.$p($outer, $end).' L '.$p($inner, $end).' A '.round($inner, 2).' '.round($inner, 2).' 0 '.$large.' 0 '.$p($inner, $angle).' Z" fill="'.$slice['color'].'" stroke="#ffffff" stroke-width="2"/>';
            }

            if ($sweep > 0.35) {
                $mid = $angle + $sweep / 2;
                $r = ($outer + $inner) / 2;
                $svg[] = self::text(round($cx + $r * cos($mid), 2), round($cy + $r * sin($mid) + 3, 2), $slice['text'], 9, '#ffffff', 'middle', 'bold');
            }

            $angle += $sweep;
        }

        $svg[] = self::text($cx, $cy + 2, $center, 16, self::INK, 'middle', 'bold');
        $svg[] = self::text($cx, $cy + 16, $caption, 8, self::MUTED, 'middle');

        return self::uri($size, $size, $svg);
    }

    /**
     * Horizontal bars: rows [label, value (>= 0, null = no bar), text printed after the bar, bold], on a scale 0..$max, with
     * an optional reference line (e.g. 100 on an efficiency chart).
     *
     * @param  list<array{label: string, value: float|null, text: string, bold?: bool}>  $rows
     */
    public static function bars(array $rows, float $max, string $color, ?float $reference = null, int $width = 460, int $rowHeight = 24): string
    {
        $labelW = 160;
        $textW = 70;
        $barW = $width - $labelW - $textW - 8;
        $height = max(1, count($rows)) * $rowHeight + 8;
        $max = $max > 0 ? $max : 1.0;
        $svg = [];

        foreach ($rows as $i => $row) {
            $top = 4 + $i * $rowHeight;
            $svg[] = self::text(0, $top + $rowHeight / 2 + 3, $row['label'], 9, self::INK, 'start', ! empty($row['bold']) ? 'bold' : 'normal');
            $svg[] = '<rect x="'.$labelW.'" y="'.($top + 5).'" width="'.$barW.'" height="'.($rowHeight - 10).'" fill="#eef2f7"/>';

            if ($row['value'] !== null && $row['value'] > 0) {
                $svg[] = '<rect x="'.$labelW.'" y="'.($top + 5).'" width="'.round(min(1.0, $row['value'] / $max) * $barW, 2).'" height="'.($rowHeight - 10).'" fill="'.$color.'"/>';
            }

            $svg[] = self::text($width - 2, $top + $rowHeight / 2 + 3, $row['text'], 9, self::INK, 'end', 'bold');
        }

        if ($reference !== null && $reference <= $max) {
            $rx = round($labelW + $reference / $max * $barW, 2);
            $svg[] = '<line x1="'.$rx.'" y1="0" x2="'.$rx.'" y2="'.$height.'" stroke="'.self::INK.'" stroke-width="1.5"/>';
        }

        return self::uri($width, $height, $svg);
    }

    /**
     * Vertical bars (a column chart): columns [label under it, value (>= 0), text printed above it], on a scale 0..$max. bars()
     * draws horizontal bars only; this is its upright sibling (the Breakdown tab's consumption bands).
     *
     * @param  list<array{label: string, value: float|null, text: string}>  $columns
     */
    public static function columns(array $columns, float $max, string $color, int $width = 460, int $height = 200): string
    {
        $top = 16;
        $bottom = 30;
        $plotH = $height - $top - $bottom;
        $slot = $width / max(1, count($columns));
        $barW = max(4, $slot * 0.6);
        $max = $max > 0 ? $max : 1.0;
        $base = $top + $plotH;
        $svg = ['<line x1="0" y1="'.$base.'" x2="'.$width.'" y2="'.$base.'" stroke="'.self::GRID.'" stroke-width="1"/>'];

        foreach ($columns as $i => $column) {
            $cx = round($slot * $i + $slot / 2, 2);
            $h = $column['value'] !== null && $column['value'] > 0 ? round(min(1.0, $column['value'] / $max) * $plotH, 2) : 0;

            if ($h > 0) {
                $svg[] = '<rect x="'.round($cx - $barW / 2, 2).'" y="'.round($base - $h, 2).'" width="'.round($barW, 2).'" height="'.$h.'" fill="'.$color.'"/>';
            }

            $svg[] = self::text($cx, round($base - $h - 3, 2), $column['text'], 8, self::INK, 'middle', 'bold');
            $svg[] = self::text($cx, $height - 16, $column['label'], 8, self::MUTED, 'middle');
        }

        return self::uri($width, $height, $svg);
    }

    /** A step (1, 2 or 5 x 10^n) giving about four grid lines up to at least $max, and the top of the scale. */
    protected static function niceScale(float $max): array
    {
        $raw = $max / 4;
        $magnitude = 10 ** floor(log10($raw));
        $step = $magnitude * (($raw / $magnitude) <= 1 ? 1 : (($raw / $magnitude) <= 2 ? 2 : (($raw / $magnitude) <= 5 ? 5 : 10)));

        return [$step, $step * ceil($max / $step)];
    }

    /** An axis number: 1.2M, 350K, 12. */
    protected static function short(float $value): string
    {
        return match (true) {
            $value >= 1_000_000 => rtrim(rtrim(number_format($value / 1_000_000, 2), '0'), '.').'M',
            $value >= 1_000 => rtrim(rtrim(number_format($value / 1_000, 1), '0'), '.').'K',
            default => rtrim(rtrim(number_format($value, 1), '0'), '.'),
        };
    }

    protected static function text(float $x, float $y, string $text, int $size, string $color, string $anchor = 'start', string $weight = 'normal'): string
    {
        return '<text x="'.$x.'" y="'.$y.'" font-family="'.self::FONT.'" font-size="'.$size.'" font-weight="'.$weight.'" fill="'.$color.'" text-anchor="'.$anchor.'">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text>';
    }

    /** @param list<string> $parts */
    protected static function uri(int $width, int $height, array $parts): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'">'.implode('', $parts).'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
