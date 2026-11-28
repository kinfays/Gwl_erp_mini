<?php

namespace Database\Seeders;

use App\Models\District;
use App\Models\DistSivReading;
use App\Models\Region;
use App\Models\User;
use App\Services\Distribution\SivService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * LOCAL demo data for Distribution (docs/22-module-distribution.md), NOT called by DatabaseSeeder:
 *
 *     php artisan db:seed --class=DistributionDemoSeeder
 *
 * Uses the Accra West region and its districts (each is created only if it is missing, so a real database keeps its own) and
 * records, THROUGH SivService acting as a super_admin so every rule applies:
 *  - Amasaman: July to October 2026, the figures of the officer's Excel sheet;
 *  - Sowutuom: July and August 2026 (demo figures), so the month view shows "Enter September 2026 first" for it;
 *  - the other districts: nothing, so they show "Not entered".
 * Refuses outside local/testing; a district that already has readings is left alone.
 */
class DistributionDemoSeeder extends Seeder
{
    public const REGION = 'Accra West';

    public const DISTRICTS = [
        'Amasaman District',
        'Sowutuom District',
        'Odorkor District',
        'Kaneshie/ Awudome District',
        'Darkuman/ Gbawe District',
    ];

    /** district => [[month, initial (first month only), final], ...] */
    public const READINGS = [
        'Amasaman District' => [
            ['2026-07', '3692194.07', '3747241.44'],
            ['2026-08', null, '3804929.72'],
            ['2026-09', null, '3874954.22'],
            ['2026-10', null, '3936523.852'],
        ],
        'Sowutuom District' => [
            ['2026-07', '1204310.50', '1241877.25'],
            ['2026-08', null, '1280455.00'],
        ],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DistributionDemoSeeder only runs in a local or testing environment.');
        }

        $actor = User::query()->whereHas('roles', fn ($roles) => $roles->where('name', 'super_admin'))->orderBy('id')->first()
            ?? throw new RuntimeException('DistributionDemoSeeder needs a super_admin account (run SuperAdminSeeder first).');

        $region = Region::query()->whereRaw('LOWER(region_name) = ?', [mb_strtolower(self::REGION)])->first()
            ?? Region::query()->create(['region_name' => self::REGION]);

        $districts = collect(self::DISTRICTS)->mapWithKeys(fn (string $name) => [$name => District::query()->firstOrCreate(
            ['region_id' => $region->id, 'district_name' => $name]
        )]);

        $siv = app(SivService::class);

        foreach (self::READINGS as $name => $months) {
            $district = $districts[$name];

            if (DistSivReading::query()->where('district_id', $district->id)->exists()) {
                $this->command?->info($name.' already has readings: left alone.');

                continue;
            }

            foreach ($months as [$month, $initial, $final]) {
                $siv->record($actor, $district->id, ['period_month' => $month, 'initial_volume' => $initial, 'final_volume' => $final]);
            }
        }

        $this->command?->info('Distribution demo data is in '.$region->region_name.'.');
    }
}
