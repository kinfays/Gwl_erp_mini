<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Distribution rework (docs/22-module-distribution.md): Supply Input Volumes are recorded PER DISTRICT, so the standalone
 * "supply point" goes and `districts` is the key.
 *
 *  1. Every supply point that has readings is mapped to ONE district BEFORE anything changes: its own district_id, else the one
 *     district of its region whose name matches (lower case, punctuation dropped, a trailing "SIV" / "District" ignored). A
 *     Head Office or regional office district never qualifies. A supply point that maps to no district or to several, or two
 *     supply points that would put two live readings on the same district and month, STOP the migration with a list, and
 *     nothing is changed: set dist_supply_points.district_id for them and run `php artisan migrate` again. Nothing is guessed.
 *  2. The readings get that district_id and its region_id; district_id becomes NOT NULL (BIGINT, like districts.id; restrict on
 *     delete). The one-live-row-per-month key moves to (district_id, live_period); supply_point_id and dist_supply_points go.
 *  3. The permission distribution.manage_supply_points and its grants are removed; district_manager is given distribution.view
 *     and the module (read-only, its own district; DistributionScope decides that).
 *
 * down() restores the old STRUCTURE (supply points table, nullable supply_point_id, the old key) and grants, not the data.
 */
return new class extends Migration
{
    private const READINGS = 'dist_siv_readings';

    private const POINTS = 'dist_supply_points';

    public function up(): void
    {
        if (Schema::hasTable(self::READINGS) && Schema::hasColumn(self::READINGS, 'supply_point_id')) {
            $map = $this->mapSupplyPoints();

            DB::transaction(function () use ($map): void {
                foreach ($map as $pointId => $district) {
                    DB::table(self::READINGS)->where('supply_point_id', $pointId)->update([
                        'district_id' => $district->id,
                        'region_id' => $district->region_id,
                    ]);
                }
            });

            Schema::table(self::READINGS, function (Blueprint $table): void {
                $table->dropForeign(['supply_point_id']);
            });

            Schema::table(self::READINGS, function (Blueprint $table): void {
                $table->dropUnique('dist_siv_readings_live_month_unique');
                $table->dropIndex('dist_siv_readings_point_month');
            });

            Schema::table(self::READINGS, function (Blueprint $table): void {
                $table->dropColumn('supply_point_id');
            });
        }

        if (Schema::hasTable(self::READINGS)) {
            if (! Schema::hasColumn(self::READINGS, 'district_id')) {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->unsignedBigInteger('district_id')->after('region_id');
                    $table->foreign('district_id')->references('id')->on('districts')->restrictOnDelete();
                });
            } else {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->unsignedBigInteger('district_id')->nullable(false)->change();
                });
            }

            if (! $this->hasIndex(self::READINGS, 'dist_siv_readings_district_month_unique')) {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->unique(['district_id', 'live_period'], 'dist_siv_readings_district_month_unique');
                });
            }

            if (! $this->hasIndex(self::READINGS, 'dist_siv_readings_district_month')) {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->index(['district_id', 'period_month'], 'dist_siv_readings_district_month');
                });
            }
        }

        Schema::dropIfExists(self::POINTS);

        $this->removeSupplyPointPermission();
        $this->grantDistrictManager();
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::POINTS)) {
            Schema::create(self::POINTS, function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('name_key', 120);
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->foreignId('district_id')->nullable()->constrained('districts')->restrictOnDelete();
                $table->boolean('is_active')->default(true)->index();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['region_id', 'name_key'], 'dist_supply_points_region_name_unique');
            });
        }

        if (Schema::hasTable(self::READINGS)) {
            if ($this->hasIndex(self::READINGS, 'dist_siv_readings_district_month_unique')) {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->dropUnique('dist_siv_readings_district_month_unique');
                });
            }

            Schema::table(self::READINGS, function (Blueprint $table): void {
                $table->unsignedBigInteger('district_id')->nullable()->change();
            });

            if (! Schema::hasColumn(self::READINGS, 'supply_point_id')) {
                Schema::table(self::READINGS, function (Blueprint $table): void {
                    $table->foreignId('supply_point_id')->nullable()->after('id')->constrained(self::POINTS)->restrictOnDelete();
                    $table->unique(['supply_point_id', 'live_period'], 'dist_siv_readings_live_month_unique');
                    $table->index(['supply_point_id', 'period_month'], 'dist_siv_readings_point_month');
                });
            }
        }

        $now = now();
        DB::table('permissions')->updateOrInsert(['name' => 'distribution.manage_supply_points'], [
            'display_name' => 'Manage Supply Points',
            'module' => Permission::MODULE_DISTRIBUTION,
            'description' => 'Manage Supply Points permission for DISTRIBUTION module',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $permissionId = DB::table('permissions')->where('name', 'distribution.manage_supply_points')->value('id');

        foreach (DB::table('roles')->whereIn('name', ['distribution_officer', 'super_admin'])->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        $managerId = DB::table('roles')->where('name', 'district_manager')->value('id');

        if ($managerId) {
            DB::table('role_permissions')->where('role_id', $managerId)
                ->whereIn('permission_id', DB::table('permissions')->where('module', Permission::MODULE_DISTRIBUTION)->pluck('id'))
                ->delete();
            DB::table('module_access')->where('role_id', $managerId)->where('module', Permission::MODULE_DISTRIBUTION)->update(['can_access' => false]);
        }
    }

    /**
     * Supply point id => district row, for every supply point that has readings. Throws, changing nothing, when any cannot be
     * mapped to exactly one district or two would collide on a district and month.
     *
     * @return array<int, object>
     */
    private function mapSupplyPoints(): array
    {
        if (! Schema::hasTable(self::POINTS)) {
            return [];
        }

        $used = DB::table(self::READINGS)->distinct()->pluck('supply_point_id')->filter()->all();
        $points = DB::table(self::POINTS)->whereIn('id', $used)->orderBy('id')->get();
        $map = [];
        $problems = [];

        foreach ($points as $point) {
            $candidates = $this->eligibleDistricts((int) $point->region_id);

            if ($point->district_id) {
                $district = $candidates->firstWhere('id', (int) $point->district_id);
                $district
                    ? $map[$point->id] = $district
                    : $problems[] = "#{$point->id} \"{$point->name}\": its district (#{$point->district_id}) is not a district of its region, or is Head Office / a regional office";

                continue;
            }

            $key = $this->nameKey($point->name);
            $matches = $candidates->filter(fn ($district) => $key !== '' && $this->nameKey($district->district_name) === $key)->values();

            if ($matches->count() === 1) {
                $map[$point->id] = $matches->first();
            } else {
                $problems[] = "#{$point->id} \"{$point->name}\" (region #{$point->region_id}): ".($matches->isEmpty()
                    ? 'no district of its region has a matching name'
                    : 'several districts match ('.$matches->pluck('district_name')->implode(', ').')');
            }
        }

        if ($problems === []) {
            $seen = [];
            $live = DB::table(self::READINGS)->whereNull('voided_at')->whereIn('supply_point_id', array_keys($map))->get(['supply_point_id', 'period_month']);

            foreach ($live as $reading) {
                $slot = $map[$reading->supply_point_id]->id.'|'.substr((string) $reading->period_month, 0, 7);

                if (isset($seen[$slot]) && $seen[$slot] !== $reading->supply_point_id) {
                    $problems[] = "supply points #{$seen[$slot]} and #{$reading->supply_point_id} both have a live reading for district #{$map[$reading->supply_point_id]->id} in ".substr((string) $reading->period_month, 0, 7);
                }

                $seen[$slot] = $reading->supply_point_id;
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Distribution rework stopped and changed nothing. These supply points could not be mapped to one district:\n - "
                .implode("\n - ", array_unique($problems))
                ."\nSet dist_supply_points.district_id for each (a district of its region, not Head Office or a regional office), then run php artisan migrate again."
            );
        }

        return $map;
    }

    /** The districts of a region that SIV is recorded for: not Head Office, not a regional office (DistributionScope's rule). */
    private function eligibleDistricts(int $regionId)
    {
        return DB::table('districts')
            ->where('region_id', $regionId)
            ->whereRaw('LOWER(district_name) NOT LIKE ?', ['%head office%'])
            ->whereRaw('LOWER(district_name) NOT LIKE ?', ['%regional office%'])
            ->get(['id', 'region_id', 'district_name']);
    }

    /** "AMASAMAN SIV" and "Amasaman District" -> "amasaman". */
    private function nameKey(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        while ($words !== [] && in_array(end($words), ['siv', 'district'], true)) {
            array_pop($words);
        }

        return implode(' ', $words);
    }

    private function removeSupplyPointPermission(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'distribution.manage_supply_points')->value('id');

        if ($permissionId) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }

    private function grantDistrictManager(): void
    {
        $roleId = DB::table('roles')->where('name', 'district_manager')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'distribution.view')->value('id');

        if (! $roleId || ! $permissionId) {
            return;
        }

        $now = now();
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        DB::table('module_access')->updateOrInsert(
            ['role_id' => $roleId, 'module' => Permission::MODULE_DISTRIBUTION],
            ['can_access' => true, 'created_at' => $now, 'updated_at' => $now]
        );
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }
};
