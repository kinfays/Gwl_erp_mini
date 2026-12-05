<?php

namespace App\Services\Commercial;

use App\Models\ComCategoryFact;
use App\Models\ComCustomerMonth;
use App\Models\ComMeterFact;
use App\Models\ComRouteFact;
use App\Models\ComUpload;
use App\Models\District;
use App\Models\Employee;
use App\Models\Region;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The ONE place that decides which districts, routes and customers a user reaches in Commercial, and whether they may upload
 * or set targets (docs/23-module-commercial.md section 3). Screens, services, exports and tests all call it; never filter by
 * region or district in Blade or in a screen.
 *
 * "Commercial districts" are the districts of a region EXCEPT the Head Office district and the region's regional office
 * district (both recognised by NAME, here and nowhere else). Reach follows where the person is BASED (`employees.district_id`):
 *  - super_admin: every region (read); uploads and sets targets for the region they pick;
 *  - Head Office staff: read-only; nothing by default, every region with `gwl.commercial_head_office_reads_regions`;
 *  - district_manager (without a Commercial role): read-only, ONLY their own district, always;
 *  - anyone based at a regional office (RCOM, a regional-office Commercial Officer, any other holder of commercial.view
 *    there): every commercial district of THEIR region; uploads with commercial.upload, sets targets with
 *    commercial.manage_targets;
 *  - anyone based at a normal district (a district-based Commercial Officer): read-only, their own district only;
 *  - no employee record / region / district: nothing.
 * Head Office shares a region id with its staff, so it is recognised by location_type and by district name, never by region.
 * Out of reach answers 404 (not 403); a read-only user who can see the place gets 403 on a write.
 *
 * Customer rows use EXACTLY the same reach (customers()) and also need commercial.view_customers. The one deliberate exception
 * is peerDistricts(): the rankings show the peer districts of the viewer's own region (three KPI figures only, see
 * RankingService::rankingPeers()).
 */
class CommercialScope
{
    public const ALL = 'all';

    public const HEAD_OFFICE = 'head_office';

    public const REGION = 'region';

    public const DISTRICT = 'district';

    public const NONE = 'none';

    // ------------------------------------------------------------------ who

    /**
     * @return array{level: string, region_id: int|null, district_id: int|null}
     */
    public function resolve(User $user): array
    {
        if ($user->hasRoles('super_admin')) {
            return ['level' => self::ALL, 'region_id' => null, 'district_id' => null];
        }

        $employee = $this->employeeOf($user);

        if ($employee?->location_type === 'HeadOffice') {
            return ['level' => self::HEAD_OFFICE, 'region_id' => null, 'district_id' => null];
        }

        if (! $employee?->region_id || ! $employee->district_id) {
            return $this->none();
        }

        $regionId = (int) $employee->region_id;
        $districtId = (int) $employee->district_id;
        $commercialRole = $user->hasRoles('regional_commercial_manager') || $user->hasRoles('commercial_officer');

        if ($user->hasRoles('district_manager') && ! $commercialRole) {
            return $this->ownDistrict($regionId, $districtId);
        }

        if ($this->isRegionalOfficeDistrict($districtId)) {
            return ['level' => self::REGION, 'region_id' => $regionId, 'district_id' => null];
        }

        return $this->ownDistrict($regionId, $districtId);
    }

    public function level(User $user): string
    {
        return $this->resolve($user)['level'];
    }

    /** Roles never widen what a user can reach, but super_admin holds every permission. */
    public function can(User $user, string $permission): bool
    {
        return $user->hasRoles('super_admin') || $user->hasPermission($permission);
    }

    public function employeeOf(User $user): ?Employee
    {
        return $user->employee ?? $user->employeeByStaffId;
    }

    public function seesAll(User $user): bool
    {
        return $user->hasRoles('super_admin');
    }

    public function headOfficeReadsRegions(): bool
    {
        return (bool) config('gwl.commercial_head_office_reads_regions', false);
    }

    /** Whether the user reads more than one region (super_admin, or Head Office with the read-all switch on). */
    public function readsManyRegions(User $user): bool
    {
        $level = $this->level($user);

        return $level === self::ALL || ($level === self::HEAD_OFFICE && $this->headOfficeReadsRegions());
    }

    public function hasReach(User $user): bool
    {
        return $this->districts($user)->exists();
    }

    /** May open the module's screens at all: commercial.view and some reach. */
    public function canRead(User $user): bool
    {
        return $this->can($user, 'commercial.view') && $this->hasReach($user);
    }

    /** May see customer-level rows (names, account numbers, balances): commercial.view_customers, same reach as the figures. */
    public function seesCustomers(User $user): bool
    {
        return $this->can($user, 'commercial.view') && $this->can($user, 'commercial.view_customers');
    }

    /** Write reach: super_admin, or someone based at a regional office. Permissions are checked separately. */
    public function writesForRegion(User $user): bool
    {
        return in_array($this->level($user), [self::ALL, self::REGION], true);
    }

    /** Upload needs commercial.upload AND the regional-office location test (the permission alone is not enough). */
    public function mayUpload(User $user): bool
    {
        return $this->writesForRegion($user) && $this->can($user, 'commercial.upload');
    }

    public function mayManageTargets(User $user): bool
    {
        return $this->writesForRegion($user) && $this->can($user, 'commercial.manage_targets');
    }

    public function mayExport(User $user): bool
    {
        return $this->can($user, 'commercial.view') && $this->can($user, 'commercial.export');
    }

    /** The one district a district-confined user reads (their landing page), or null for everyone else. */
    public function ownDistrictId(User $user): ?int
    {
        $scope = $this->resolve($user);

        return $scope['level'] === self::DISTRICT ? $scope['district_id'] : null;
    }

    /** The user's own region when their reach is one region (regional office staff), else null. */
    public function ownRegionId(User $user): ?int
    {
        $scope = $this->resolve($user);

        return in_array($scope['level'], [self::REGION, self::DISTRICT], true) ? $scope['region_id'] : null;
    }

    /** Short, stable label of the user's reach, for cache keys (two users with the same reach share cached figures). */
    public function keyFor(User $user): string
    {
        $scope = $this->resolve($user);

        return $scope['level'].':'.($scope['district_id'] ?? $scope['region_id'] ?? '')
            .($scope['level'] === self::HEAD_OFFICE && $this->headOfficeReadsRegions() ? ':regions' : '');
    }

    // ------------------------------------------------------------------ districts

    /** @return Builder<District> the commercial districts the user may read. */
    public function districts(User $user): Builder
    {
        $scope = $this->resolve($user);
        $query = $this->commercialDistricts();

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

    /** @return Builder<Region> the regions that have commercial districts the user may read (for the region picker). */
    public function regions(User $user): Builder
    {
        return Region::query()->whereIn('regions.id', $this->districts($user)->select('districts.region_id'));
    }

    /** @throws ModelNotFoundException answered as 404 */
    public function findDistrict(User $user, int|string $id): District
    {
        return $this->districts($user)->whereKey($id)->firstOrFail();
    }

    /** @throws ModelNotFoundException answered as 404 */
    public function findRegion(User $user, int|string $id): Region
    {
        return $this->regions($user)->whereKey($id)->firstOrFail();
    }

    /**
     * The region a screen shows: the user's own (regional and district staff), else the one picked (super_admin, Head Office
     * reading every region) or the first they reach. Null with no reach.
     */
    public function regionFor(User $user, int|string|null $picked = null): ?int
    {
        if (! $this->readsManyRegions($user)) {
            $own = $this->ownRegionId($user);

            return $own && $this->districts($user)->exists() ? $own : null;
        }

        if ($picked && $this->regions($user)->whereKey((int) $picked)->exists()) {
            return (int) $picked;
        }

        return $this->regions($user)->orderBy('region_name')->value('regions.id');
    }

    // ------------------------------------------------------------------ the deliberate exception: ranking peers

    /**
     * THE ONE EXCEPTION to district scoping (docs/23-module-commercial.md section 3): the commercial districts of the viewer's
     * own region, so a district user can see where they stand among their peers. Only RankingService::rankingPeers() (and the
     * NRW twin below) may call it, and it returns only name, actual, target, efficiency and rank of the three KPIs (one group, one month): never routes,
     * balances, categories, customers or anything else. Readers of many regions get the region they picked.
     *
     * The NRW ranking (NrwService::rankingPeers(), the only other caller) asks with `commercial.view_nrw` and returns ONLY
     * name, NRW % and rank (plus is_you).
     *
     * @return Builder<District>
     */
    public function peerDistricts(User $user, int|string|null $regionId = null, string $permission = 'commercial.view'): Builder
    {
        $region = $this->regionFor($user, $regionId);

        return $region && $this->can($user, $permission)
            ? $this->commercialDistricts()->where('districts.region_id', $region)
            : $this->commercialDistricts()->whereRaw('1 = 0');
    }

    // ------------------------------------------------------------------ uploads and figures

    /** @return Builder<Region> the regions the user may upload for or set targets of (super_admin: all; regional office: own). */
    public function writableRegions(User $user): Builder
    {
        $scope = $this->resolve($user);

        return match ($scope['level']) {
            self::ALL => Region::query()->whereIn('regions.id', $this->commercialDistricts()->select('districts.region_id')),
            self::REGION => Region::query()->whereKey($scope['region_id']),
            default => Region::query()->whereRaw('1 = 0'),
        };
    }

    /**
     * Refuses a write for this region unless the user may write there: 404 when it is outside their reach (as if it did not
     * exist), 403 when they can see it but are read-only (district staff, a district manager, Head Office). The permission is
     * the caller's (service) check.
     */
    public function authorizeRegionWrite(User $user, int|string $regionId): Region
    {
        $region = $this->regions($user)->whereKey((int) $regionId)->first();
        abort_unless($region, 404);
        abort_unless($this->writableRegions($user)->whereKey($region->id)->exists(), 403, 'You can view these figures but not upload or change them.');

        return $region;
    }

    /** @return Builder<ComUpload> uploads (every status) of the regions the user may upload for (the Uploads screen). */
    public function uploads(User $user): Builder
    {
        return ComUpload::query()->whereIn('com_uploads.region_id', $this->writableRegions($user)->select('regions.id'));
    }

    /** @throws ModelNotFoundException answered as 404 */
    public function findUpload(User $user, int|string $id): ComUpload
    {
        return $this->uploads($user)->whereKey($id)->firstOrFail();
    }

    /** @return Builder<ComUpload> the LIVE uploads of the regions the user reads (what every figure is built from). */
    public function liveUploads(User $user): Builder
    {
        return ComUpload::query()->live()->whereIn('com_uploads.region_id', $this->districts($user)->select('districts.region_id'));
    }

    /** @return Builder<ComRouteFact> route facts of live uploads, in the user's districts, counted groups only. */
    public function routeFacts(User $user): Builder
    {
        return Vocabulary::applySegment($this->ofLiveDistricts(ComRouteFact::query(), $user), Vocabulary::ALL, 'com_route_facts.segment');
    }

    /** @return Builder<ComCategoryFact> counted groups only */
    public function categoryFacts(User $user): Builder
    {
        return Vocabulary::applySegment($this->ofLiveDistricts(ComCategoryFact::query(), $user), Vocabulary::ALL, 'com_category_facts.segment');
    }

    /** @return Builder<ComMeterFact> counted groups only */
    public function meterFacts(User $user): Builder
    {
        return Vocabulary::applySegment($this->ofLiveDistricts(ComMeterFact::query(), $user), Vocabulary::ALL, 'com_meter_facts.segment');
    }

    /**
     * Customer rows of LIVE uploads, in the user's districts: the same reach as the district figures, plus
     * commercial.view_customers. A district user can never reach another district's customer, by id, account number or name.
     * Only counted categories (Private, Government): a customer in a Not counted, unmapped or blank category is never read
     * (CategoryGroups::applyCounted(), the one filter), so no list, count, search or account page shows one.
     *
     * @return Builder<ComCustomerMonth>
     */
    public function customers(User $user): Builder
    {
        $query = ComCustomerMonth::query();

        if (! $this->seesCustomers($user)) {
            return $query->whereRaw('1 = 0');
        }

        return CategoryGroups::applyCounted($this->ofLiveDistricts($query, $user));
    }

    /**
     * One account in one month, inside the reach. Anything else (another district's account, an account the user cannot see)
     * answers 404.
     *
     * @throws ModelNotFoundException
     */
    public function findCustomer(User $user, string $accountNo, int|string $uploadId): ComCustomerMonth
    {
        return $this->customers($user)
            ->where('com_customer_months.upload_id', (int) $uploadId)
            ->where('com_customer_months.account_no', $accountNo)
            ->firstOrFail();
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    protected function ofLiveDistricts(Builder $query, User $user): Builder
    {
        $table = $query->getModel()->getTable();

        return $query
            ->whereIn("{$table}.district_id", $this->districts($user)->select('districts.id'))
            ->whereIn("{$table}.upload_id", ComUpload::query()->live()->select('com_uploads.id'));
    }

    // ------------------------------------------------------------------ the district rules (by name, here only)

    /** @return Builder<District> every district Commercial counts: not Head Office, not a regional office. */
    public function commercialDistricts(): Builder
    {
        return District::query()
            ->whereRaw('LOWER(districts.district_name) NOT LIKE ?', ['%head office%'])
            ->whereRaw('LOWER(districts.district_name) NOT LIKE ?', ['%regional office%']);
    }

    /** @return Builder<District> the regional office districts (where uploads and targets are done). */
    public function regionalOfficeDistricts(): Builder
    {
        return District::query()->whereRaw('LOWER(districts.district_name) LIKE ?', ['%regional office%']);
    }

    public function isRegionalOfficeDistrict(?int $districtId): bool
    {
        return $districtId !== null && $this->regionalOfficeDistricts()->whereKey($districtId)->exists();
    }

    /** @return array{level: string, region_id: int|null, district_id: int|null} */
    private function ownDistrict(int $regionId, int $districtId): array
    {
        return $this->commercialDistricts()->whereKey($districtId)->exists()
            ? ['level' => self::DISTRICT, 'region_id' => $regionId, 'district_id' => $districtId]
            : $this->none();
    }

    /** @return array{level: string, region_id: null, district_id: null} */
    private function none(): array
    {
        return ['level' => self::NONE, 'region_id' => null, 'district_id' => null];
    }
}
