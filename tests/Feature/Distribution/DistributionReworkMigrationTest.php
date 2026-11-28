<?php

namespace Tests\Feature\Distribution;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Migration 2026_11_28_000001_rework_distribution_per_district: rolled back to the supply point structure, given old-style rows,
 * and run again, exactly as on a database that ran the first Distribution migrations.
 */
class DistributionReworkMigrationTest extends DistributionTestCase
{
    private object $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = require database_path('migrations/2026_11_28_000001_rework_distribution_per_district.php');
        $this->migration->down();

        $this->assertTrue(Schema::hasTable('dist_supply_points'), 'sanity: the old structure is back');
        $this->assertTrue(Schema::hasColumn('dist_siv_readings', 'supply_point_id'));
    }

    public function test_readings_are_moved_to_the_district_of_their_supply_point_and_the_supply_point_concept_goes(): void
    {
        $byName = $this->supplyPoint('AMASAMAN SIV', null);
        $byDistrict = $this->supplyPoint('Odorkor booster', $this->odorkor->id);
        $this->oldReading($byName, '2026-07-01', '3692194.070', '3747241.440', '55047.370');
        $this->oldReading($byName, '2026-08-01', '3747241.440', '3804929.720', '57688.280');
        $this->oldReading($byDistrict, '2026-07-01', '10.000', '20.000', '10.000');

        $this->migration->up();

        $this->assertFalse(Schema::hasTable('dist_supply_points'));
        $this->assertFalse(Schema::hasColumn('dist_siv_readings', 'supply_point_id'));
        $this->assertSame(
            [[$this->amasaman->id, '2026-07'], [$this->amasaman->id, '2026-08'], [$this->odorkor->id, '2026-07']],
            DB::table('dist_siv_readings')->orderBy('id')->get()->map(fn ($row) => [(int) $row->district_id, substr($row->period_month, 0, 7)])->all()
        );
        $this->assertSame([$this->accraWest->id], DB::table('dist_siv_readings')->distinct()->pluck('region_id')->map(fn ($id) => (int) $id)->all());

        // The chain carries on per district from the migrated rows.
        $this->assertSame('3804929.720', $this->siv()->prefillInitial($this->amasaman));

        $this->assertFalse(Permission::query()->where('name', 'distribution.manage_supply_points')->exists());
        $this->assertSame(['distribution.view'], Role::query()->where('name', 'district_manager')->firstOrFail()->permissions()->where('module', 'distribution')->pluck('name')->all());
    }

    public function test_a_supply_point_that_maps_to_no_district_stops_the_migration_naming_it_and_changes_nothing(): void
    {
        $good = $this->supplyPoint('AMASAMAN SIV', null);
        $mystery = $this->supplyPoint('MYSTERY SIV', null);
        $office = $this->supplyPoint('Booster', $this->regionalOffice->id);
        $this->oldReading($good, '2026-07-01', '1.000', '2.000', '1.000');
        $this->oldReading($mystery, '2026-07-01', '1.000', '2.000', '1.000');
        $this->oldReading($office, '2026-07-01', '1.000', '2.000', '1.000');

        try {
            $this->migration->up();
            $this->fail('An unmappable supply point must stop the migration.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("#{$mystery} \"MYSTERY SIV\"", $e->getMessage());
            $this->assertStringContainsString('no district of its region has a matching name', $e->getMessage());
            $this->assertStringContainsString("#{$office} \"Booster\"", $e->getMessage(), 'a regional office district never qualifies');
            $this->assertStringNotContainsString('AMASAMAN', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('dist_supply_points'));
        $this->assertTrue(Schema::hasColumn('dist_siv_readings', 'supply_point_id'));
        $this->assertSame(0, DB::table('dist_siv_readings')->whereNotNull('district_id')->count(), 'nothing was moved');
    }

    public function test_two_supply_points_landing_on_the_same_district_and_month_stop_the_migration(): void
    {
        $a = $this->supplyPoint('AMASAMAN SIV', null);
        $b = $this->supplyPoint('Amasaman booster', $this->amasaman->id);
        $this->oldReading($a, '2026-07-01', '1.000', '2.000', '1.000');
        $this->oldReading($b, '2026-07-01', '5.000', '6.000', '1.000');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("supply points #{$a} and #{$b} both have a live reading for district #{$this->amasaman->id} in 2026-07");

        $this->migration->up();
    }

    private function supplyPoint(string $name, ?int $districtId): int
    {
        return DB::table('dist_supply_points')->insertGetId([
            'name' => $name,
            'name_key' => mb_strtolower($name),
            'region_id' => $this->accraWest->id,
            'district_id' => $districtId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function oldReading(int $pointId, string $month, string $initial, string $final, string $supplied): void
    {
        DB::table('dist_siv_readings')->insert([
            'supply_point_id' => $pointId,
            'region_id' => $this->accraWest->id,
            'district_id' => null,
            'period_month' => $month,
            'live_period' => $month,
            'initial_volume' => $initial,
            'final_volume' => $final,
            'volume_supplied' => $supplied,
            'lock_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
