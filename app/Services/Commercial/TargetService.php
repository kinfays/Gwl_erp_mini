<?php

namespace App\Services\Commercial;

use App\Models\AuditLog;
use App\Models\ComDistrictMonthlyTarget;
use App\Models\Permission;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The monthly targets of each district (docs/23-module-commercial.md section 2.2): ONE value per district, group (Private,
 * Government = `mda`), KPI (sales m3, billing and collection GH¢) and year, which is the target of EVERY month of that year.
 * The ONLY writer of `com_district_monthly_targets` (the old yearly `com_targets` is never read or written).
 *
 *  - A blank is "no target": no row, never 0. Clearing a value deletes its row. Zero and negative are refused.
 *  - Writing needs commercial.manage_targets AND the regional-office reach (CommercialScope::authorizeRegionWrite: 404 for
 *    another region, 403 for read-only staff); super_admin names the region. A district outside the actor's reach in that
 *    region is a 404, decided before anything typed is looked at, and re-read inside the actor's scope in the transaction.
 *  - One audit row per save: region, year and, per group and KPI, the NUMBER of cells changed (and cleared). Never a value.
 *  - The books version of the region is bumped after every save that changed something, so every efficiency (past months
 *    of the year included: one value is run against each month) is worked out again.
 *
 * Totals (Private + Government), the year's target (value x 12), region totals and efficiencies are CommercialKpiService's,
 * never worked out here.
 */
class TargetService
{
    /** The groups that have targets: the counted groups, Private and Government (MDAs). */
    public const SEGMENTS = [CategoryGroups::PRIVATE, CategoryGroups::MDA];

    public const KPIS = ['sales', 'billing', 'collection'];

    public function __construct(protected CommercialScope $scope) {}

    /**
     * The stored monthly values of the districts for the year; null = no target.
     *
     * @param  iterable<int>  $districtIds
     * @return array<int, array<string, array{sales: string|null, billing: int|null, collection: int|null}>> [district][segment][kpi]
     */
    public function forYear(iterable $districtIds, int $year): array
    {
        $ids = collect($districtIds)->map(fn ($id) => (int) $id)->unique()->values();
        $targets = [];

        foreach ($ids as $id) {
            $targets[$id] = self::blank();
        }

        if ($ids->isEmpty()) {
            return $targets;
        }

        $rows = ComDistrictMonthlyTarget::query()->whereIn('district_id', $ids)->where('year', $year)->whereIn('segment', self::SEGMENTS)->whereIn('kpi', self::KPIS)->get();

        foreach ($rows as $row) {
            $targets[(int) $row->district_id][$row->segment][$row->kpi] = self::valueOf($row);
        }

        return $targets;
    }

    /** @return array<string, array{sales: null, billing: null, collection: null}> */
    public static function blank(): array
    {
        return array_fill_keys(self::SEGMENTS, array_fill_keys(self::KPIS, null));
    }

    /**
     * Saves the typed monthly values of the region's districts for the year. Rows keyed by district id, then group, then KPI:
     * [12 => ['private' => ['sales' => '57,104.48', 'billing' => '', ...], 'mda' => [...]]]. A blank clears that target; a
     * group or KPI left out of the array is left as it is.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return int how many cells changed
     */
    public function save(User $actor, int|string $regionId, int $year, array $rows): int
    {
        abort_unless($this->scope->can($actor, 'commercial.manage_targets'), 403, 'You do not have permission to set targets.');
        $region = $this->scope->authorizeRegionWrite($actor, $regionId);

        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Choose a year between 2000 and 2100.']);
        }

        $districts = $this->districtsOf($actor, $region)->get()->keyBy('id');

        // Reach first: a district of another region (or Head Office, a regional office) is as if it did not exist.
        foreach (array_keys($rows) as $districtId) {
            abort_unless(is_numeric($districtId) && $districts->has((int) $districtId), 404);
        }

        [$parsed, $errors] = $this->parse($rows, $districts->map(fn ($d) => $d->district_name)->all());

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changes = DB::transaction(function () use ($actor, $region, $year, $parsed): array {
            // Re-read the districts inside the actor's scope: a district moved away since the screen opened is refused.
            $locked = $this->districtsOf($actor, $region)->whereKey(array_keys($parsed))->lockForUpdate()->pluck('districts.id')->map(fn ($id) => (int) $id)->all();
            abort_unless(count($locked) === count($parsed), 404);

            $existing = ComDistrictMonthlyTarget::query()->whereIn('district_id', array_keys($parsed))->where('year', $year)->lockForUpdate()->get()
                ->keyBy(fn ($row) => $row->district_id.'|'.$row->segment.'|'.$row->kpi);
            $changes = [];

            foreach ($parsed as $districtId => $segments) {
                foreach ($segments as $segment => $kpis) {
                    foreach ($kpis as $kpi => $value) {
                        $row = $existing->get($districtId.'|'.$segment.'|'.$kpi);
                        $before = $row ? self::valueOf($row) : null;

                        if ($before === $value) {
                            continue;
                        }

                        $key = $segment.'|'.$kpi;
                        $changes[$key] ??= ['segment' => $segment, 'kpi' => $kpi, 'cells' => 0, 'cleared' => 0];
                        $changes[$key]['cells']++;

                        if ($value === null) {
                            $row->delete();
                            $changes[$key]['cleared']++;

                            continue;
                        }

                        $column = $kpi === 'sales' ? ['monthly_m3' => $value, 'monthly_pesewas' => null] : ['monthly_m3' => null, 'monthly_pesewas' => $value];

                        if ($row) {
                            $row->fill($column + ['updated_by_user_id' => $actor->id])->save();
                        } else {
                            ComDistrictMonthlyTarget::query()->create($column + [
                                'region_id' => $region->id,
                                'district_id' => $districtId,
                                'segment' => $segment,
                                'kpi' => $kpi,
                                'year' => $year,
                                'created_by_user_id' => $actor->id,
                                'updated_by_user_id' => $actor->id,
                            ]);
                        }
                    }
                }
            }

            if ($changes !== []) {
                AuditLog::record('commercial.set_targets', Permission::MODULE_COMMERCIAL, Region::class, $region->id, null, null, [
                    'region_id' => $region->id,
                    'year' => $year,
                    'cells_changed' => array_sum(array_column($changes, 'cells')),
                    'changes' => array_values($changes),
                ]);
            }

            return $changes;
        });

        if ($changes !== []) {
            CommercialBooksVersion::touch($region->id);
        }

        return array_sum(array_column($changes, 'cells'));
    }

    /** The commercial districts of the region that the actor reaches. */
    protected function districtsOf(User $actor, Region $region)
    {
        return $this->scope->districts($actor)->where('districts.region_id', $region->id);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  array<int, string>  $names
     * @return array{0: array<int, array<string, array<string, string|int|null>>>, 1: array<string, string>}
     */
    protected function parse(array $rows, array $names): array
    {
        $parsed = [];
        $errors = [];

        foreach ($rows as $districtId => $segments) {
            $districtId = (int) $districtId;
            $parsed[$districtId] = [];

            foreach (self::SEGMENTS as $segment) {
                if (! is_array($segments) || ! is_array($segments[$segment] ?? null)) {
                    continue;
                }

                foreach (self::KPIS as $kpi) {
                    if (! array_key_exists($kpi, $segments[$segment])) {
                        continue;
                    }

                    $typed = $segments[$segment][$kpi];
                    $typed = is_scalar($typed) || $typed === null ? trim((string) $typed) : '#';

                    if ($typed === '') {
                        $parsed[$districtId][$segment][$kpi] = null;

                        continue;
                    }

                    $value = $kpi === 'sales' ? Volume::fromTyped($typed) : Money::fromTyped($typed);
                    $zero = $value !== null && bccomp((string) $value, '0', 3) === 0;

                    if ($value === null || $zero) {
                        $errors["{$districtId}.{$segment}.{$kpi}"] = ($names[$districtId] ?? 'District').', '.Vocabulary::segmentLabel($segment).' '.$kpi.': '.($zero
                            ? 'a target must be above zero. Leave the box empty for no target.'
                            : ($kpi === 'sales'
                                ? 'type the monthly volume in m3, for example 57,104.48 (up to 3 decimals, not negative).'
                                : 'type the monthly amount in GH¢, for example 1,250,000.00 (up to 2 decimals, not negative).'));

                        continue;
                    }

                    $parsed[$districtId][$segment][$kpi] = $value;
                }
            }

            if ($parsed[$districtId] === []) {
                unset($parsed[$districtId]);
            }
        }

        return [$parsed, $errors];
    }

    protected static function valueOf(ComDistrictMonthlyTarget $row): string|int|null
    {
        return $row->kpi === 'sales'
            ? ($row->monthly_m3 !== null ? Volume::normalise($row->monthly_m3) : null)
            : $row->monthly_pesewas;
    }
}
