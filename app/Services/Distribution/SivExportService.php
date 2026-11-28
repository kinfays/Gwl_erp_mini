<?php

namespace App\Services\Distribution;

use App\Models\District;
use Illuminate\Support\Carbon;

/**
 * Builds the Supply Input Volumes exports as the titled-tables array the shared App\Exports\Shared\TitledReportExport writes:
 * the month view (one month, the districts of one region in the user's reach) and the year view (one district, one year).
 * Both read SivService's tables, so volumes are the STORED values (volume_supplied is never recomputed here) at their full 3
 * decimals and totals are SivService's bcmath sums. A month or district with no record is written "Not yet recorded", never 0.
 */
class SivExportService
{
    public const NOT_RECORDED = 'Not yet recorded';

    public function __construct(protected SivService $siv) {}

    /** @param array{rows: list<array>, total: string|null, entered: int, count: int, month: Carbon} $table SivService::monthTable() */
    public function month(array $table, string $regionLabel): array
    {
        $rows = [];

        foreach ($table['rows'] as $row) {
            $reading = $row['reading'];
            $rows[] = $reading
                ? [$row['district']->district_name, $this->number($reading->initial_volume), $this->number($reading->final_volume), $this->number($reading->volume_supplied), 'Entered']
                : [$row['district']->district_name, self::NOT_RECORDED, self::NOT_RECORDED, self::NOT_RECORDED, 'Not entered'];
        }

        $rows[] = ['Total supplied', '', '', $table['total'] !== null ? $this->number($table['total']) : self::NOT_RECORDED, $table['entered'].' of '.$table['count'].' districts entered'];

        return [
            'title' => 'Supply Input Volumes by district',
            'meta' => ['Region' => $regionLabel, 'Month' => $table['month']->format('F Y')],
            'row_count' => $table['count'],
            'notes' => $this->notes(),
            'tables' => [[
                'title' => $table['month']->format('F Y'),
                'headings' => ['District', 'Initial volume (m3)', 'Final volume (m3)', 'Volume supplied (m3)', 'Status'],
                'rows' => $rows,
            ]],
        ];
    }

    public function year(District $district, int $year): array
    {
        $table = $this->siv->yearTable($district, $year);
        $rows = [];

        foreach ($table['rows'] as $row) {
            $reading = $row['reading'];
            $rows[] = $reading
                ? [$row['month']->format('F Y'), $this->number($reading->initial_volume), $this->number($reading->final_volume), $this->number($reading->volume_supplied)]
                : [$row['month']->format('F Y'), self::NOT_RECORDED, self::NOT_RECORDED, self::NOT_RECORDED];
        }

        $rows[] = ['Total '.$year, '', $table['recorded'].' of 12 months recorded', $table['total'] !== null ? $this->number($table['total']) : self::NOT_RECORDED];

        $district->loadMissing('region');

        return [
            'title' => 'Supply Input Volumes of a district',
            'meta' => ['District' => $district->district_name, 'Region' => (string) $district->region?->region_name, 'Year' => (string) $year],
            'row_count' => $table['recorded'],
            'notes' => $this->notes(),
            'tables' => [[
                'title' => (string) $year,
                'headings' => ['Month', 'Initial volume (m3)', 'Final volume (m3)', 'Volume supplied (m3)'],
                'rows' => $rows,
            ]],
        ];
    }

    /** @return list<string> */
    protected function notes(): array
    {
        return [
            'Volumes are in cubic metres (m3), to 3 decimal places.',
            'Volume supplied is the final volume less the initial volume of the month; each month of a district starts at its previous month\'s final reading.',
            'A month or district marked "Not yet recorded" has no reading; it is not zero. Voided months are left out.',
        ];
    }

    /** An Excel number cell (every xlsx number is a double); the exact 3-decimal value stays in the database. */
    protected function number(string|int|null $value): float
    {
        return (float) Volume::normalise($value);
    }
}
