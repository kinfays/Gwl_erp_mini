<?php

namespace App\Services\Commercial;

use App\Models\ComUpload;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads and adds up the immutable monthly facts (com_route_facts, com_category_facts, com_meter_facts) of LIVE uploads, so the
 * KPI screens never scan the customer rows. It only sums (bcmath for volumes, integers for pesewas): every ratio, target and
 * efficiency is CommercialKpiService's, and who may see which district is decided by the callers through CommercialScope
 * (this class is given district ids already inside the reach).
 *
 * A "figures" array: accounts, billed_accounts, owing_accounts, sales (m3 string), water_charge, billing, collection (= Total
 * Payments, CommercialKpiService::totalPayments()) and its parts paid, prev_month_payment, offset_payment, adjusted (Revenue
 * Adjustment), closing (net Balance Due), owed, credit (pesewas, a credit kept as a positive amount), unbilled, estimated
 * (both estimates: "billed on an estimate"), estimated_faulty, faulty, disconnected, and the billing-quality figures
 * unbilled_billing, estimated_billing and the split of the two estimates estimate_no_meter / estimate_system (counts) and
 * estimate_no_meter_billing / estimate_system_billing (NULL when a month cannot be split; a sum with such a month is NULL).
 * Every fact row carries its group (`segment`), written from CategoryGroups; only the counted groups are ever read
 * (Vocabulary::applySegment()).
 */
class FactReader
{
    /** @var array<int, array<string, int>> */
    private array $months = [];

    /** @return array<string, int> 'Y-m' => live upload id of the region, newest first */
    public function liveMonths(int $regionId): array
    {
        // Remembered for this instance only while the region's books version is unchanged (a publish or void bumps it).
        return $this->months[$regionId.'|'.CommercialBooksVersion::current($regionId)] ??= ComUpload::query()
            ->live()
            ->where('region_id', $regionId)
            ->orderByDesc('period_month')
            ->get(['id', 'period_month'])
            ->mapWithKeys(fn (ComUpload $upload) => [Period::key($upload->period_month) => (int) $upload->id])
            ->all();
    }

    public static function empty(): array
    {
        return [
            'accounts' => 0, 'billed_accounts' => 0, 'owing_accounts' => 0, 'sales' => '0.000', 'water_charge' => 0,
            'billing' => 0, 'collection' => 0, 'paid' => 0, 'prev_month_payment' => 0, 'offset_payment' => 0, 'adjusted' => 0,
            'closing' => 0, 'owed' => 0, 'credit' => 0, 'unbilled' => 0, 'estimated' => 0,
            'estimated_faulty' => 0, 'faulty' => 0, 'disconnected' => 0,
            'unbilled_billing' => 0, 'estimated_billing' => 0,
            'estimate_no_meter' => 0, 'estimate_no_meter_billing' => 0, 'estimate_system' => 0, 'estimate_system_billing' => 0,
        ];
    }

    /** The figures that are NULL for a month whose two estimates cannot be told apart: a sum with such a month stays NULL. */
    public const SPLIT_KEYS = ['estimate_no_meter', 'estimate_no_meter_billing', 'estimate_system', 'estimate_system_billing'];

    public static function add(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            if (in_array($key, self::SPLIT_KEYS, true)) {
                $a[$key] = $value === null || (array_key_exists($key, $a) && $a[$key] === null) ? null : ($a[$key] ?? 0) + (int) $value;

                continue;
            }

            $a[$key] = $key === 'sales' ? Volume::add($a[$key] ?? '0', $value) : ($a[$key] ?? 0) + (int) $value;
        }

        return $a;
    }

    /**
     * District figures of the uploads for the segment (from the category facts).
     *
     * @param  list<int>  $uploadIds
     * @param  list<int>  $districtIds
     * @return array<int, array<int, array>> [upload id][district id] => figures
     */
    public function districtFigures(array $uploadIds, array $districtIds, string $segment): array
    {
        $out = [];

        foreach ($this->categoryRows($uploadIds, $districtIds, $segment) as $row) {
            $out[(int) $row->upload_id][(int) $row->district_id] = self::add($out[(int) $row->upload_id][(int) $row->district_id] ?? self::empty(), $this->figures($row));
        }

        return $out;
    }

    /**
     * District figures of the uploads split by group, for the targets (Private, Government) and the All view's Total.
     *
     * @param  list<int>  $uploadIds
     * @param  list<int>  $districtIds
     * @return array<int, array<int, array<string, array>>> [upload id][district id][segment] => figures
     */
    public function districtFiguresBySegment(array $uploadIds, array $districtIds): array
    {
        $out = [];

        foreach ($this->categoryRows($uploadIds, $districtIds, Vocabulary::ALL) as $row) {
            $out[(int) $row->upload_id][(int) $row->district_id][$row->segment] = self::add($out[(int) $row->upload_id][(int) $row->district_id][$row->segment] ?? self::empty(), $this->figures($row));
        }

        return $out;
    }

    /**
     * Category figures of the uploads (the category mix).
     *
     * @return array<int, array<string, array>> [upload id][category code] => figures
     */
    public function categoryFigures(array $uploadIds, array $districtIds, string $segment): array
    {
        $out = [];

        foreach ($this->categoryRows($uploadIds, $districtIds, $segment) as $row) {
            $out[(int) $row->upload_id][(string) $row->service_category] = self::add($out[(int) $row->upload_id][(string) $row->service_category] ?? self::empty(), $this->figures($row));
        }

        return $out;
    }

    /**
     * Category figures of one upload in the given districts, by the group stored on each fact (the company report's blocks).
     *
     * @param  list<int>  $districtIds
     * @return array<string, array<string, array>> [segment][category code] => figures
     */
    public function categoryFiguresByGroup(int $uploadId, array $districtIds): array
    {
        $out = [];

        foreach ($this->categoryRows([$uploadId], $districtIds, Vocabulary::ALL) as $row) {
            $segment = (string) $row->segment;
            $code = (string) $row->service_category;
            $out[$segment][$code] = self::add($out[$segment][$code] ?? self::empty(), $this->figures($row));
        }

        return $out;
    }

    /**
     * The uploads among these whose collection lacks Prev Month Payment and Offset Payment.
     *
     * @param  list<int>  $uploadIds
     * @return list<int>
     */
    public function partialUploads(array $uploadIds): array
    {
        return $uploadIds === [] ? [] : ComUpload::query()->whereKey($uploadIds)->where('collection_partial', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Route figures of one district in one upload. A route is ALWAYS district + code; this is one district's routes.
     *
     * @return array<string, array> route code => figures
     */
    public function routeFigures(int $uploadId, int $districtId, string $segment): array
    {
        $query = DB::table('com_route_facts')->where('upload_id', $uploadId)->where('district_id', $districtId);
        Vocabulary::applySegment($query, $segment);
        $out = [];

        foreach ($query->get() as $row) {
            $out[(string) $row->route_code] = self::add($out[(string) $row->route_code] ?? self::empty(), $this->figures($row));
        }

        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Route figures of one upload in several districts (already inside the viewer's reach), for the Breakdown tab's top routes.
     * A route is ALWAYS district + code, so the result is keyed by both and the same code of two districts stays two routes.
     *
     * @param  list<int>  $districtIds
     * @return array<int, array<string, array>> [district id][route code] => figures
     */
    public function routeFiguresIn(int $uploadId, array $districtIds, string $segment): array
    {
        if ($districtIds === []) {
            return [];
        }

        $query = DB::table('com_route_facts')->where('upload_id', $uploadId)->whereIn('district_id', $districtIds);
        Vocabulary::applySegment($query, $segment);
        $out = [];

        foreach ($query->get() as $row) {
            $district = (int) $row->district_id;
            $code = (string) $row->route_code;
            $out[$district][$code] = self::add($out[$district][$code] ?? self::empty(), $this->figures($row));
        }

        return $out;
    }

    /**
     * Meter health: accounts, estimated bills, billing and collection by meter status.
     *
     * @return array<int, array<string, array{accounts: int, estimated: int, billing: int, collection: int}>> [upload id][W|F|N|U]
     */
    public function meterFigures(array $uploadIds, array $districtIds, string $segment): array
    {
        if ($uploadIds === [] || $districtIds === []) {
            return [];
        }

        $query = DB::table('com_meter_facts')->whereIn('upload_id', $uploadIds)->whereIn('district_id', $districtIds);
        Vocabulary::applySegment($query, $segment);
        $out = [];

        foreach ($query->get() as $row) {
            $cell = $out[(int) $row->upload_id][(string) $row->meter_status] ?? ['accounts' => 0, 'estimated' => 0, 'billing' => 0, 'collection' => 0];
            $cell['accounts'] += (int) $row->accounts;
            $cell['estimated'] += (int) $row->estimated_count;
            $cell['billing'] += (int) $row->billing;
            $cell['collection'] += (int) $row->collection;
            $out[(int) $row->upload_id][(string) $row->meter_status] = $cell;
        }

        return $out;
    }

    /** @return Collection<int, object> */
    protected function categoryRows(array $uploadIds, array $districtIds, string $segment)
    {
        if ($uploadIds === [] || $districtIds === []) {
            return collect();
        }

        $query = DB::table('com_category_facts')->whereIn('upload_id', $uploadIds)->whereIn('district_id', $districtIds);
        Vocabulary::applySegment($query, $segment);

        return $query->get();
    }

    protected function figures(object $row): array
    {
        return [
            'accounts' => (int) $row->accounts,
            'billed_accounts' => (int) $row->billed_accounts,
            'owing_accounts' => (int) $row->owing_accounts,
            'sales' => Volume::normalise($row->volume),
            'water_charge' => (int) $row->water_charge,
            'billing' => (int) $row->billing,
            'collection' => (int) $row->collection,
            'paid' => (int) $row->paid_this_month,
            'prev_month_payment' => (int) $row->prev_month_payment,
            'offset_payment' => (int) $row->offset_payment,
            'adjusted' => (int) $row->adjusted,
            'closing' => (int) $row->balance_due,
            'owed' => (int) $row->owed_balance,
            'credit' => (int) $row->credit_balance,
            'unbilled' => (int) $row->unbilled_count,
            'estimated' => (int) $row->estimated_count,
            'estimated_faulty' => (int) $row->estimated_faulty_count,
            'faulty' => (int) $row->faulty_or_no_meter_count,
            'disconnected' => (int) $row->disconnected_count,
            'unbilled_billing' => (int) ($row->unbilled_billing ?? 0),
            'estimated_billing' => (int) ($row->estimated_billing ?? 0),
            'estimate_no_meter' => $row->estimate_no_meter_count === null ? null : (int) $row->estimate_no_meter_count,
            'estimate_no_meter_billing' => $row->estimate_no_meter_billing === null ? null : (int) $row->estimate_no_meter_billing,
            'estimate_system' => $row->estimate_system_count === null ? null : (int) $row->estimate_system_count,
            'estimate_system_billing' => $row->estimate_system_billing === null ? null : (int) $row->estimate_system_billing,
        ];
    }
}
