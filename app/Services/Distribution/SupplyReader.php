<?php

namespace App\Services\Distribution;

use App\Models\DistSivReading;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Read-only: the Supply Input Volumes of a set of districts and months, for anything outside the SIV screens that needs the
 * water supplied (today only the NRW calculation, Services/Commercial/NrwService). It is the ONLY way another module reaches
 * SIV: nothing outside Services/Distribution queries `dist_siv_readings`.
 *
 *  - Supplied is the STORED `volume_supplied` that SivService::supplied() wrote. It is never recomputed here or by a caller.
 *  - Only live readings count (a voided month is "not entered"). Every (district, month) asked for comes back, so a month
 *    with no reading is said, never a missing key or a zero.
 *  - Districts are always narrowed by Distribution's own rules: forViewer() by DistributionScope::districts() (what that user
 *    reaches in Distribution); forDistricts() by DistributionScope::sivDistricts() only, for a caller that has already scoped
 *    the districts with ITS module's scope (the Commercial NRW screen, through CommercialScope). Ids outside are dropped.
 *  - `previous_final` is the Final of the district's latest live reading BEFORE that month (null for its first month), so the
 *    caller can see whether the chain is broken. Whether it is, and with what tolerance, is the caller's rule (NrwService).
 */
class SupplyReader
{
    /** SIV status of a (district, month): a live reading exists, or not. */
    public const ENTERED = 'entered';

    public const NOT_ENTERED = 'not_entered';

    public function __construct(protected DistributionScope $scope) {}

    /**
     * @param  iterable<int>  $districtIds
     * @param  list<string>  $months  'Y-m'
     * @return array<int, array<string, array{district_id: int, month: string, initial: string|null, final: string|null, volume_supplied: string|null, previous_final: string|null, status: string}>>
     */
    public function forViewer(User $user, iterable $districtIds, array $months): array
    {
        $ids = $this->ids($districtIds);
        $allowed = $ids === [] ? [] : $this->scope->districts($user)->whereKey($ids)->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        return $this->read($allowed, $months);
    }

    /**
     * For a caller whose own module's scope already chose the districts. Only SIV districts are read.
     *
     * @param  iterable<int>  $districtIds
     * @param  list<string>  $months  'Y-m'
     * @return array<int, array<string, array{district_id: int, month: string, initial: string|null, final: string|null, volume_supplied: string|null, previous_final: string|null, status: string}>>
     */
    public function forDistricts(iterable $districtIds, array $months): array
    {
        $ids = $this->ids($districtIds);
        $allowed = $ids === [] ? [] : $this->scope->sivDistricts()->whereKey($ids)->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        return $this->read($allowed, $months);
    }

    /**
     * The months ('Y-m', newest first) in which any of these SIV districts has a live reading.
     *
     * @param  iterable<int>  $districtIds
     * @return list<string>
     */
    public function months(iterable $districtIds): array
    {
        $ids = $this->ids($districtIds);

        if ($ids === []) {
            return [];
        }

        return DistSivReading::query()->live()
            ->whereIn('district_id', $this->scope->sivDistricts()->whereKey($ids)->select('districts.id'))
            ->orderByDesc('period_month')
            ->pluck('period_month')
            ->map(fn ($month) => Carbon::parse($month)->format('Y-m'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $districtIds
     * @param  list<string>  $months
     */
    protected function read(array $districtIds, array $months): array
    {
        $months = array_values(array_unique(array_filter($months, fn ($m) => is_string($m) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m))));
        sort($months);

        if ($districtIds === [] || $months === []) {
            return [];
        }

        $last = Carbon::createFromFormat('Y-m-d', end($months).'-01')->endOfMonth()->format('Y-m-d 23:59:59');

        // Every live reading up to the last month asked for: the months themselves and the one before each (a district has at
        // most twelve a year, so this stays small).
        $readings = DistSivReading::query()->live()
            ->whereIn('district_id', $districtIds)
            ->where('period_month', '<=', $last)
            ->orderBy('period_month')
            ->get(['district_id', 'period_month', 'initial_volume', 'final_volume', 'volume_supplied'])
            ->groupBy('district_id');

        $out = [];

        foreach ($districtIds as $districtId) {
            $chain = $readings->get($districtId, collect())->keyBy(fn (DistSivReading $r) => $r->period_month->format('Y-m'));

            foreach ($months as $month) {
                $reading = $chain->get($month);
                $previous = $chain->filter(fn ($r, string $key) => $key < $month)->last();

                $out[$districtId][$month] = [
                    'district_id' => $districtId,
                    'month' => $month,
                    'initial' => $reading ? Volume::normalise($reading->initial_volume) : null,
                    'final' => $reading ? Volume::normalise($reading->final_volume) : null,
                    'volume_supplied' => $reading ? Volume::normalise($reading->volume_supplied) : null,
                    'previous_final' => $previous ? Volume::normalise($previous->final_volume) : null,
                    'status' => $reading ? self::ENTERED : self::NOT_ENTERED,
                ];
            }
        }

        return $out;
    }

    /** @return list<int> */
    protected function ids(iterable $districtIds): array
    {
        return collect($districtIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }
}
