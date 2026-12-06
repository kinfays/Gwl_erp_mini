<?php

namespace App\Console\Commands\Commercial;

use App\Models\Region;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Money;
use App\Services\Commercial\RevenueForecastService;
use App\Services\Commercial\Vocabulary;
use Illuminate\Console\Command;

/**
 * Checks the indicative forecast against history (docs/23-module-commercial.md section 16): for every uploaded month with
 * enough months before it, the one-month-ahead forecast made from the earlier months only, against what was uploaded.
 * Totals of a region (or one district) only; nothing is written. Every figure is RevenueForecastService::backtest()'s.
 */
class ForecastBacktest extends Command
{
    protected $signature = 'commercial:forecast-backtest {region : region id or name} {--district= : one district id of the region} {--segment=private : private, mda or all}';

    protected $description = 'Compare the indicative revenue forecast with the months that were then uploaded';

    public function handle(RevenueForecastService $forecasts, CommercialScope $scope): int
    {
        $value = (string) $this->argument('region');
        $region = Region::query()->whereKey(ctype_digit($value) ? (int) $value : 0)->orWhere('region_name', $value)->first();

        if (! $region) {
            $this->error('No such region.');

            return self::FAILURE;
        }

        $districts = $scope->commercialDistricts()->where('districts.region_id', $region->id);

        if ($this->option('district')) {
            $districts->whereKey((int) $this->option('district'));
        }

        $ids = $districts->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            $this->error('No commercial district found.');

            return self::FAILURE;
        }

        $segment = Vocabulary::segment((string) $this->option('segment'));
        $rows = $forecasts->backtest($region->id, $ids, $segment);

        if ($rows === []) {
            $this->warn('Not enough uploaded months to back-test (at least '.(RevenueForecastService::minMonths() + 1).' are needed).');

            return self::SUCCESS;
        }

        $this->table(
            ['Month', 'KPI', 'Forecast (GH¢)', 'Actual (GH¢)', 'Error', 'Inside range'],
            array_map(fn ($row) => [
                $row['month'], $row['kpi'], Money::format($row['forecast']), Money::format($row['actual']),
                $row['error_percent'] === null ? '-' : number_format($row['error_percent'], 1).'%',
                $row['inside_range'] ? 'yes' : 'no',
            ], $rows),
        );

        foreach (RevenueForecastService::KPIS as $kpi) {
            $mine = array_filter($rows, fn ($row) => $row['kpi'] === $kpi && $row['error_percent'] !== null);

            if ($mine !== []) {
                $inside = count(array_filter($mine, fn ($row) => $row['inside_range']));
                $this->line(sprintf('%s: %d months tested, %d inside the range.', ucfirst($kpi), count($mine), $inside));
            }
        }

        $this->line(RevenueForecastService::INDICATIVE);

        return self::SUCCESS;
    }
}
