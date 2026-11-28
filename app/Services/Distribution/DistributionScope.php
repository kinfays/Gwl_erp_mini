<?php

namespace App\Services\Distribution;

use App\Models\District;
use App\Models\DistSivReading;
use App\Models\Region;
use App\Models\User;
use App\Services\Transport\TransportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The ONE place that decides which districts (and so which Supply Input Volumes readings) a user reaches in Distribution, and
 * whether they may write there (docs/22-module-distribution.md). Screens, services, exports and tests all call it; never filter
 * by region or district in Blade or in a screen.
 *
 * SIV is recorded per DISTRICT. Only "SIV districts" count: every district EXCEPT the Head Office district and a region's
 * regional office district (both recognised by name, like TransportScope recognises Head Office). Reach:
 *  - super_admin: every SIV district; writes in any (each write names its district);
 *  - Head Office staff: read-only; by default nothing (Head Office is not an SIV district), or every region's SIV districts when
 *    `gwl.distribution_head_office_reads_regions` is on;
 *  - district_manager (without distribution_officer): read-only, ONLY their own district (`employees.district_id`);
 *  - everyone else with an employee region (distribution_officer, or any other role given distribution.view): the SIV
 *    districts of THEIR region; writing also needs distribution.record_siv (checked by the services). Head Office shares a
 *    region id with its staff, so the Head Office district is excluded by name, never by region;
 *  - no employee record / region (or a district manager with no district): nothing.
 * Out of reach answers 404 (not 403); a read-only user who can see the district gets 403 on a write.
 */
class DistributionScope
{
    public const ALL = 'all';

    public const HEAD_OFFICE = 'head_office';

    public const REGION = 'region';

    public const DISTRICT = 'district';

    public const NONE = 'none';

    public function __construct(protected TransportScope $transport) {}

    // ------------------------------------------------------------------ who

    /**
     * @return array{level: string, region_id: int|null, district_id: int|null}
     */
    public function resolve(User $user): array
    {
        $base = $this->transport->resolve($user);

        if ($base['level'] === TransportScope::ALL) {
            return ['level' => self::ALL, 'region_id' => null, 'district_id' => null];
        }

        if ($base['level'] === TransportScope::HEAD_OFFICE) {
            return ['level' => self::HEAD_OFFICE, 'region_id' => null, 'district_id' => null];
        }

        $employee = $this->transport->employeeOf($user);

        if ($user->hasRoles('district_manager') && ! $user->hasRoles('distribution_officer')) {
            return $employee?->district_id
                ? ['level' => self::DISTRICT, 'region_id' => $employee->region_id ? (int) $employee->region_id : null, 'district_id' => (int) $employee->district_id]
                : ['level' => self::NONE, 'region_id' => null, 'district_id' => null];
        }

        return $base['level'] === TransportScope::REGION
            ? ['level' => self::REGION, 'region_id' => $base['region_id'], 'district_id' => null]
            : ['level' => self::NONE, 'region_id' => null, 'district_id' => null];
    }

    public function level(User $user): string
    {
        return $this->resolve($user)['level'];
    }

    /** Roles never widen what a user can reach, but super_admin holds every permission. */
    public function can(User $user, string $permission): bool
    {
        return $this->transport->can($user, $permission);
    }

    public function seesAll(User $user): bool
    {
        return $this->transport->seesAll($user);
    }

    public function isHeadOffice(User $user): bool
    {
        return $this->level($user) === self::HEAD_OFFICE;
    }

    public function headOfficeReadsRegions(): bool
    {
        return (bool) config('gwl.distribution_head_office_reads_regions', false);
    }

    /** Whether the user reads more than one region (super_admin, or Head Office with the read-all switch on). */
    public function readsManyRegions(User $user): bool
    {
        $level = $this->level($user);

        return $level === self::ALL || ($level === self::HEAD_OFFICE && $this->headOfficeReadsRegions());
    }

    /** Whether the user's reach allows writing at all (super_admin or regional staff). Permissions are checked separately. */
    public function canWrite(User $user): bool
    {
        return in_array($this->level($user), [self::ALL, self::REGION], true);
    }

    /** Whether the user may record / edit / void readings: write reach AND distribution.record_siv. */
    public function mayRecord(User $user): bool
    {
        return $this->canWrite($user) && $this->can($user, 'distribution.record_siv');
    }

    /** The one district a district manager is confined to (their landing page), or null for everyone else. */
    public function ownDistrictId(User $user): ?int
    {
        $scope = $this->resolve($user);

        return $scope['level'] === self::DISTRICT ? $scope['district_id'] : null;
    }

    /** The user's own region when their reach is one region (regional staff), else null. */
    public function ownRegionId(User $user): ?int
    {
        $scope = $this->resolve($user);

        return $scope['level'] === self::REGION ? $scope['region_id'] : null;
    }

    public function hasReach(User $user): bool
    {
        return $this->level($user) !== self::NONE;
    }

    /** Short, stable label of the user's reach, for cache keys. */
    public function keyFor(User $user): string
    {
        $scope = $this->resolve($user);

        return $scope['level'].':'.($scope['district_id'] ?? $scope['region_id'] ?? '')
            .($scope['level'] === self::HEAD_OFFICE && $this->headOfficeReadsRegions() ? ':regions' : '');
    }

    // ------------------------------------------------------------------ reading

    /** @return Builder<District> the SIV districts the user may read. */
    public function districts(User $user): Builder
    {
        $scope = $this->resolve($user);
        $query = $this->sivDistricts();

        return match ($scope['level']) {
            self::ALL => $query,
            self::HEAD_OFFICE => $this->headOfficeReadsRegions() ? $query : $query->whereRaw('1 = 0'),
            self::REGION => $query->where('districts.region_id', $scope['region_id']),
            self::DISTRICT => $query->whereKey($scope['district_id']),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * The user's districts narrowed to one region when they read several and picked one (a filter inside the reach, never a
     * widening of it). For anyone else the pick is ignored.
     *
     * @return Builder<District>
     */
    public function districtsIn(User $user, int|string|null $regionId): Builder
    {
        $query = $this->districts($user);

        if ($regionId && $this->readsManyRegions($user)) {
            $query->where('districts.region_id', (int) $regionId);
        }

        return $query;
    }

    /** @return Builder<Region> the regions that have SIV districts the user may read (for the region picker). */
    public function regions(User $user): Builder
    {
        return Region::query()->whereIn('regions.id', $this->districts($user)->select('districts.region_id'));
    }

    /** @return Builder<DistSivReading> readings (live and voided) of the districts the user may read. */
    public function readings(User $user): Builder
    {
        $query = DistSivReading::query();

        return $query->whereIn($query->qualifyColumn('district_id'), $this->districts($user)->select('districts.id'));
    }

    /** @throws ModelNotFoundException answered as 404 */
    public function findDistrict(User $user, int|string $id): District
    {
        return $this->districts($user)->whereKey($id)->firstOrFail();
    }

    /** @throws ModelNotFoundException answered as 404 */
    public function findReading(User $user, int|string $id): DistSivReading
    {
        return $this->readings($user)->whereKey($id)->firstOrFail();
    }

    public function containsDistrict(User $user, District $district): bool
    {
        return $this->districts($user)->whereKey($district->getKey())->exists();
    }

    // ------------------------------------------------------------------ writing

    /**
     * Refuses a write in this district unless the user may write there: 404 when it is outside their reach (as if it did not
     * exist), 403 when they can see it but are read-only (Head Office, a district manager). The permission is the service's.
     */
    public function authorizeWrite(User $user, District $district): District
    {
        abort_unless($this->containsDistrict($user, $district), 404);
        abort_unless($this->canWrite($user), 403, 'You can view these supply input volumes but not record or change them.');

        return $district;
    }

    // ------------------------------------------------------------------ the SIV district rule

    /** @return Builder<District> every district SIV is recorded for: not Head Office, not a regional office. */
    public function sivDistricts(): Builder
    {
        return District::query()
            ->whereRaw('LOWER(districts.district_name) NOT LIKE ?', ['%head office%'])
            ->whereRaw('LOWER(districts.district_name) NOT LIKE ?', ['%regional office%']);
    }
}
