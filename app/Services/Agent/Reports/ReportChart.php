<?php

namespace App\Services\Agent\Reports;

use App\Services\Commercial\DashboardChartSvg;

/**
 * Draws the chart of a report block as an SVG data URI with the app's one PDF chart drawer (DashboardChartSvg: line and
 * horizontal bars). The figures are drawn as given: nothing is computed here. Every chart block also carries its figures as a
 * table, which the renderers print under it.
 */
class ReportChart
{
    public static function svg(?array $chart): ?string
    {
        return match ($chart['type'] ?? null) {
            'line' => DashboardChartSvg::line(
                array_values(array_map('strval', $chart['labels'] ?? [])),
                array_values(array_map(fn (array $series) => [
                    'label' => (string) $series['label'],
                    'values' => array_values($series['values']),
                    'color' => (string) ($series['color'] ?? '#1f5fa8'),
                ], $chart['series'] ?? [])),
            ),
            'bars' => DashboardChartSvg::bars(
                array_values(array_map(fn (array $row) => [
                    'label' => (string) $row['label'],
                    'value' => $row['value'] === null ? null : (float) $row['value'],
                    'text' => (string) $row['text'],
                ], $chart['rows'] ?? [])),
                (float) ($chart['max'] ?? 0),
                (string) ($chart['color'] ?? '#1f5fa8'),
                isset($chart['reference']) ? (float) $chart['reference'] : null,
            ),
            default => null,
        };
    }
}
