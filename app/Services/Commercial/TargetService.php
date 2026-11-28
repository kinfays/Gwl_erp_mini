<?php

namespace App\Services\Commercial;

use App\Models\AuditLog;
use App\Models\ComTarget;
use App\Models\District;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The yearly Private targets of each district (docs/23-module-commercial.md section 2): sales (m3), billing and collection
 * (GH¢). The ONLY writer of `com_targets`. A blank is "no target" (NULL, never 0). The month target, efficiency, year-to-date
 * and region total are CommercialKpiService's, never worked out here.
 *
 * Writing needs commercial.manage_targets AND the regional-office reach (CommercialScope::authorizeRegionWrite: 404 for another
 * region, 403 for read-only staff); super_admin names the region. One audit row per district changed: ids, the year and the
 * NAMES of the fields changed, never a value.
 */
class TargetService
{
    public const FIELDS = ['sales' => 'sales_m3', 'billing' => 'billing_pesewas', 'collection' => 'collection_pesewas'];

    public function __construct(protected CommercialScope $scope) {}

    /**
     * @param  iterable<int>  $districtIds
     * @return array<int, array{sales: string|null, billing: int|null, collection: int|null}>
     */
    public function forYear(iterable $districtIds, int $year): array
    {
        $ids = collect($districtIds)->map(fn ($id) => (int) $id)->unique()->values();
        $rows = ComTarget::query()->whereIn('district_id', $ids)->where('year', $year)->get()->keyBy('district_id');
        $targets = [];

        foreach ($ids as $id) {
            $row = $rows->get($id);
            $targets[$id] = [
                'sales' => $row?->sales_m3 !== null ? Volume::normalise($row->sales_m3) : null,
                'billing' => $row?->billing_pesewas,
                'collection' => $row?->collection_pesewas,
            ];
        }

        return $targets;
    }

    /**
     * Saves the typed targets of the region's districts for the year. Rows keyed by district id, each
     * ['sales' => '1,234.5', 'billing' => '12,000.00', 'collection' => ''] (blank clears the target).
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return int how many districts changed
     */
    public function save(User $actor, int|string $regionId, int $year, array $rows): int
    {
        abort_unless($this->scope->can($actor, 'commercial.manage_targets'), 403, 'You do not have permission to set targets.');
        $region = $this->scope->authorizeRegionWrite($actor, $regionId);

        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Choose a year between 2000 and 2100.']);
        }

        $districts = $this->scope->commercialDistricts()->where('districts.region_id', $region->id)->get()->keyBy('id');
        $parsed = [];
        $errors = [];

        foreach ($rows as $districtId => $values) {
            // A district of another region (or Head Office, a regional office) is as if it did not exist.
            abort_unless($districts->has((int) $districtId), 404);
            $name = $districts[(int) $districtId]->district_name;

            foreach (['sales', 'billing', 'collection'] as $field) {
                $typed = trim((string) ($values[$field] ?? ''));

                if ($typed === '') {
                    $parsed[(int) $districtId][$field] = null;

                    continue;
                }

                $value = $field === 'sales' ? Volume::fromTyped($typed) : Money::fromTyped($typed);

                if ($value === null) {
                    $errors["{$districtId}.{$field}"] = $name.': '.($field === 'sales'
                        ? 'type the sales target in m3, for example 2,500,000 (up to 3 decimals, not negative).'
                        : 'type the amount in GH¢, for example 28,000,000.00 (up to 2 decimals, not negative).');

                    continue;
                }

                $parsed[(int) $districtId][$field] = $value;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changed = DB::transaction(function () use ($actor, $region, $year, $parsed): int {
            $existing = ComTarget::query()->whereIn('district_id', array_keys($parsed))->where('year', $year)->lockForUpdate()->get()->keyBy('district_id');
            $count = 0;

            foreach ($parsed as $districtId => $values) {
                $row = $existing->get($districtId);
                $before = [
                    'sales' => $row?->sales_m3 !== null ? Volume::normalise($row->sales_m3) : null,
                    'billing' => $row?->billing_pesewas,
                    'collection' => $row?->collection_pesewas,
                ];
                $changedKeys = [];

                foreach (['sales', 'billing', 'collection'] as $field) {
                    if ($before[$field] !== $values[$field]) {
                        $changedKeys[] = self::FIELDS[$field];
                    }
                }

                if ($changedKeys === []) {
                    continue;
                }

                $attributes = [
                    'region_id' => $region->id,
                    'sales_m3' => $values['sales'],
                    'billing_pesewas' => $values['billing'],
                    'collection_pesewas' => $values['collection'],
                    'updated_by_user_id' => $actor->id,
                ];

                if ($row) {
                    $row->fill($attributes)->save();
                } else {
                    $row = ComTarget::query()->create(['district_id' => $districtId, 'year' => $year] + $attributes);
                }

                AuditLog::record('commercial.set_targets', Permission::MODULE_COMMERCIAL, District::class, $districtId, null, null, [
                    'region_id' => $region->id,
                    'year' => $year,
                    'target_id' => $row->id,
                    'changed' => $changedKeys,
                ]);
                $count++;
            }

            return $count;
        });

        if ($changed > 0) {
            CommercialBooksVersion::touch($region->id);
        }

        return $changed;
    }
}
