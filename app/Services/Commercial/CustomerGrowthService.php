<?php

namespace App\Services\Commercial;

use App\Models\ComCustomerMonth;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY place for new, lost and returned customers (docs/23-module-commercial.md section 5.6), from com_customer_months of
 * LIVE uploads, read through CommercialScope::customers() (same reach as the debtors; never in the rankings).
 *
 *  - An account is its account number across months (its route or district may change; history follows the account).
 *  - New = in this month's live upload and in NO earlier live upload of the same region.
 *  - Lost = in the previous uploaded month and not in this one.
 *  - Returned = not in the previous uploaded month but seen in an earlier one (not counted as new).
 *  - The region's first upload is the baseline: it has no "new" figure ("needs one more month"). When an uploaded month is
 *    missing in between, this month's figures include the gap (said on screen).
 *  - New and returned are counted in the district (and route) the account is in THIS month; lost in the one it was in before.
 * A replaced upload simply stops being live, so every later month is worked out again from what is live now. Customer rows
 * older than gwl.commercial_customer_months_keep months are pruned: an account last seen before that would count as new again.
 */
class CustomerGrowthService
{
    public const WINDOWS = ['month' => 'This month', '3m' => 'Last 3 months', '6m' => 'Last 6 months', 'year' => 'This year'];

    public const SORTS = ['first_month', 'account_no', 'account_name', 'route_code', 'billed', 'paid'];

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
    ) {}

    /**
     * Per district, for one month: new, lost, returned, net change, the customer base (accounts, billed accounts) and what the
     * new customers were billed and paid (and how many paid anything).
     */
    public function month(User $user, string $month, string $segment, ?int $districtId = null, int|string|null $region = null): array
    {
        $ctx = $this->context($user, $month, $region);
        $segment = Vocabulary::segment($segment);
        $empty = ['month' => $month, 'baseline' => true, 'gap' => false, 'previous_month' => null, 'districts' => [], 'total' => null, 'routes' => []];

        if (! $ctx['upload_id']) {
            return $empty;
        }

        $key = 'commercial:growth:'.md5($this->scope->keyFor($user).'|'.$ctx['region_id'].'|'.$month.'|'.$segment.'|'.$districtId.'|'.CommercialBooksVersion::fingerprint([$ctx['region_id']]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), function () use ($user, $ctx, $segment, $districtId, $month) {
            $names = $this->scope->districts($user)->pluck('district_name', 'districts.id')->all();
            $baseline = $ctx['previous_upload_id'] === null;
            $rows = [];
            $routes = [];
            $blank = ['new' => 0, 'returned' => 0, 'lost' => 0, 'accounts' => 0, 'billed' => 0, 'new_billing' => 0, 'new_collection' => 0, 'new_paid_count' => 0, 'new_not_billed' => 0];

            // The base this month (accounts and billed accounts).
            foreach ($this->current($user, $ctx, $segment, $districtId)->toBase()
                ->selectRaw('com_customer_months.district_id as d, com_customer_months.route_code as r, COUNT(*) as n, SUM(CASE WHEN com_customer_months.month_total > 0 THEN 1 ELSE 0 END) as b')
                ->groupBy('com_customer_months.district_id', 'com_customer_months.route_code')->get() as $g) {
                $rows[(int) $g->d] ??= $blank;
                $rows[(int) $g->d]['accounts'] += (int) $g->n;
                $rows[(int) $g->d]['billed'] += (int) $g->b;
                $routes[(int) $g->d.'|'.$g->r] ??= $blank + ['district_id' => (int) $g->d, 'route_code' => (string) $g->r];
                $routes[(int) $g->d.'|'.$g->r]['accounts'] += (int) $g->n;
                $routes[(int) $g->d.'|'.$g->r]['billed'] += (int) $g->b;
            }

            if (! $baseline) {
                $new = $this->current($user, $ctx, $segment, $districtId);
                $this->whereNew($new, $ctx);

                foreach ($new->toBase()
                    ->selectRaw('com_customer_months.district_id as d, com_customer_months.route_code as r, COUNT(*) as n, SUM(com_customer_months.month_total) as billing, SUM(com_customer_months.paid_this_month) as paid, SUM(CASE WHEN com_customer_months.paid_this_month > 0 THEN 1 ELSE 0 END) as payers, SUM(CASE WHEN com_customer_months.month_total <= 0 THEN 1 ELSE 0 END) as unbilled')
                    ->groupBy('com_customer_months.district_id', 'com_customer_months.route_code')->get() as $g) {
                    foreach ([&$rows[(int) $g->d], &$routes[(int) $g->d.'|'.$g->r]] as &$target) {
                        $target ??= $blank;
                        $target['new'] += (int) $g->n;
                        $target['new_billing'] += (int) $g->billing;
                        $target['new_collection'] += (int) $g->paid;
                        $target['new_paid_count'] += (int) $g->payers;
                        $target['new_not_billed'] += (int) $g->unbilled;
                    }
                    unset($target);
                }

                $returned = $this->current($user, $ctx, $segment, $districtId);
                $this->whereReturned($returned, $ctx);

                foreach ($returned->toBase()->selectRaw('com_customer_months.district_id as d, com_customer_months.route_code as r, COUNT(*) as n')
                    ->groupBy('com_customer_months.district_id', 'com_customer_months.route_code')->get() as $g) {
                    $rows[(int) $g->d] ??= $blank;
                    $rows[(int) $g->d]['returned'] += (int) $g->n;
                    $routes[(int) $g->d.'|'.$g->r] ??= $blank + ['district_id' => (int) $g->d, 'route_code' => (string) $g->r];
                    $routes[(int) $g->d.'|'.$g->r]['returned'] += (int) $g->n;
                }

                // Lost: in the previous uploaded month (its district and route then), not in this one.
                $lost = $this->scope->customers($user)->where('com_customer_months.upload_id', $ctx['previous_upload_id']);
                Vocabulary::applySegment($lost, $segment, 'com_customer_months.is_private');

                if ($districtId) {
                    $lost->where('com_customer_months.district_id', $districtId);
                }

                $lost->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as now_rows')
                    ->whereColumn('now_rows.account_no', 'com_customer_months.account_no')
                    ->where('now_rows.upload_id', $ctx['upload_id']));

                foreach ($lost->toBase()->selectRaw('com_customer_months.district_id as d, com_customer_months.route_code as r, COUNT(*) as n')
                    ->groupBy('com_customer_months.district_id', 'com_customer_months.route_code')->get() as $g) {
                    $rows[(int) $g->d] ??= $blank;
                    $rows[(int) $g->d]['lost'] += (int) $g->n;
                    $routes[(int) $g->d.'|'.$g->r] ??= $blank + ['district_id' => (int) $g->d, 'route_code' => (string) $g->r];
                    $routes[(int) $g->d.'|'.$g->r]['lost'] += (int) $g->n;
                }
            }

            $out = [];
            $total = $blank;

            foreach ($rows as $d => $row) {
                $row['net'] = $row['new'] + $row['returned'] - $row['lost'];
                $out[] = ['district_id' => $d, 'name' => $names[$d] ?? 'District'] + $row;

                foreach ($blank as $k => $v) {
                    $total[$k] += $row[$k];
                }
            }

            usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));
            $total['net'] = $total['new'] + $total['returned'] - $total['lost'];

            $routeRows = array_values(array_map(fn ($r) => $r + ['net' => $r['new'] + $r['returned'] - $r['lost']], $routes));
            usort($routeRows, fn ($a, $b) => [$names[$a['district_id']] ?? '', $a['route_code']] <=> [$names[$b['district_id']] ?? '', $b['route_code']]);

            return [
                'month' => $month,
                'baseline' => $baseline,
                'gap' => $ctx['gap'],
                'previous_month' => $ctx['previous_month'],
                'districts' => $out,
                'total' => ['name' => 'Total'] + $total,
                'routes' => array_map(fn ($r) => $r + ['district_name' => $names[$r['district_id']] ?? ''], $routeRows),
            ];
        });
    }

    /**
     * New and lost by month for every uploaded month of the region (the chart), oldest first.
     *
     * @return list<array{month: string, baseline: bool, gap: bool, new: int, lost: int, returned: int, net: int, accounts: int}>
     */
    public function series(User $user, string $segment, ?int $districtId = null, int|string|null $region = null, int $limit = 24): array
    {
        $regionId = $this->scope->regionFor($user, $region);
        $months = $regionId ? array_reverse(array_slice(array_keys($this->facts->liveMonths($regionId)), 0, $limit)) : [];
        $series = [];

        foreach ($months as $month) {
            $m = $this->month($user, $month, $segment, $districtId, $region);
            $series[] = ['month' => $month, 'baseline' => $m['baseline'], 'gap' => $m['gap']] + array_intersect_key($m['total'] ?? [], array_flip(['new', 'lost', 'returned', 'net', 'accounts']));
        }

        return $series;
    }

    /**
     * The list of new customers first seen within the window up to the month: account, name, route, category, first month,
     * billed and paid so far (from their first month to this one).
     *
     * @return array{page: LengthAwarePaginator, rows: list<array>, baseline: bool}
     */
    public function newCustomers(User $user, string $month, string $segment, ?int $districtId, string $window, string $search, string $sort, string $dir, int $page, int $perPage = 25, int|string|null $region = null): array
    {
        $ctx = $this->context($user, $month, $region);
        $query = $this->newQuery($user, $ctx, $segment, $districtId, $window, $search);
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'first_month';
        $column = match ($sort) {
            'first_month' => 'com_customer_months.period_month',
            'billed' => 'billed_so_far',
            'paid' => 'paid_so_far',
            default => 'com_customer_months.'.$sort,
        };

        $paginator = $query->orderBy($column, $dir === 'asc' ? 'asc' : 'desc')->orderBy('com_customer_months.account_no')
            ->paginate($perPage, ['*'], 'page', max(1, $page));

        return ['page' => $paginator, 'rows' => $this->describeNew($paginator->getCollection()->all()), 'baseline' => $ctx['first_month'] === null || $ctx['first_month'] === $month];
    }

    public function exportNew(User $user, string $month, string $segment, ?int $districtId, string $window, string $search, int $cap, int|string|null $region = null): array
    {
        $ctx = $this->context($user, $month, $region);
        $query = $this->newQuery($user, $ctx, $segment, $districtId, $window, $search)->orderByDesc('com_customer_months.period_month')->orderBy('com_customer_months.account_no');
        $count = (clone $query)->count();

        return $count > $cap ? ['count' => $count, 'rows' => []] : ['count' => $count, 'rows' => $this->describeNew($query->get()->all())];
    }

    /** @return Builder<ComCustomerMonth> each new account once, at its first month inside the window */
    protected function newQuery(User $user, array $ctx, string $segment, ?int $districtId, string $window, string $search): Builder
    {
        $uploads = $ctx['region_id'] ? $this->facts->liveMonths($ctx['region_id']) : [];
        $month = $ctx['month'];
        $start = match ($window) {
            '3m' => Period::fromKey($month)->subMonths(2)->format('Y-m'),
            '6m' => Period::fromKey($month)->subMonths(5)->format('Y-m'),
            'year' => substr($month, 0, 4).'-01',
            default => $month,
        };

        // The baseline (first) upload never has "new" customers.
        $ids = array_values(array_filter($uploads, fn (string $key) => $key >= $start && $key <= $month && $key !== $ctx['first_month'], ARRAY_FILTER_USE_KEY));

        $query = $this->scope->customers($user)->whereIn('com_customer_months.upload_id', $ids === [] ? [0] : $ids);
        Vocabulary::applySegment($query, Vocabulary::segment($segment), 'com_customer_months.is_private');

        if ($districtId) {
            $query->where('com_customer_months.district_id', $districtId);
        }

        // New at that row's month: no earlier live upload of the region has the account.
        $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as earlier')
            ->whereColumn('earlier.account_no', 'com_customer_months.account_no')
            ->whereColumn('earlier.period_month', '<', 'com_customer_months.period_month')
            ->whereIn('earlier.upload_id', array_values($uploads) ?: [0]));

        $live = array_values(array_filter($uploads, fn (string $key) => $key <= $month, ARRAY_FILTER_USE_KEY)) ?: [0];
        $sum = fn (string $column) => DB::table('com_customer_months as sofar')
            ->selectRaw('COALESCE(SUM(sofar.'.$column.'), 0)')
            ->whereColumn('sofar.account_no', 'com_customer_months.account_no')
            ->whereIn('sofar.upload_id', $live);

        $query->select('com_customer_months.*')
            ->selectSub($sum('month_total'), 'billed_so_far')
            ->selectSub($sum('paid_this_month'), 'paid_so_far');

        $search = trim($search);

        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("com_customer_months.account_no LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(com_customer_months.account_name) LIKE ? ESCAPE '!'", [mb_strtolower($like)]));
        }

        return $query;
    }

    protected function describeNew(array $rows): array
    {
        return array_map(fn (ComCustomerMonth $row) => [
            'account_no' => (string) $row->account_no,
            'account_name' => (string) $row->account_name,
            'district_id' => (int) $row->district_id,
            'route_code' => (string) $row->route_code,
            'category' => (string) $row->service_category,
            'category_label' => Vocabulary::categoryLabel((string) $row->service_category),
            'first_month' => Period::key($row->period_month),
            'billed' => (int) $row->billed_so_far,
            'paid' => (int) $row->paid_so_far,
            'not_yet_billed' => (int) $row->billed_so_far <= 0,
        ], $rows);
    }

    /** @return Builder<ComCustomerMonth> the month's rows in the reach, segment and district */
    protected function current(User $user, array $ctx, string $segment, ?int $districtId): Builder
    {
        $query = $this->scope->customers($user)->where('com_customer_months.upload_id', $ctx['upload_id']);
        Vocabulary::applySegment($query, $segment, 'com_customer_months.is_private');

        if ($districtId) {
            $query->where('com_customer_months.district_id', $districtId);
        }

        return $query;
    }

    protected function whereNew(Builder $query, array $ctx): void
    {
        $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as earlier')
            ->whereColumn('earlier.account_no', 'com_customer_months.account_no')
            ->whereIn('earlier.upload_id', $ctx['earlier_upload_ids'] ?: [0]));
    }

    protected function whereReturned(Builder $query, array $ctx): void
    {
        $older = array_values(array_diff($ctx['earlier_upload_ids'], [$ctx['previous_upload_id']]));

        $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as prev')
            ->whereColumn('prev.account_no', 'com_customer_months.account_no')
            ->where('prev.upload_id', $ctx['previous_upload_id']))
            ->whereExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as older')
                ->whereColumn('older.account_no', 'com_customer_months.account_no')
                ->whereIn('older.upload_id', $older ?: [0]));
    }

    /** @return array{region_id: int|null, month: string, upload_id: int|null, previous_upload_id: int|null, previous_month: string|null, earlier_upload_ids: list<int>, first_month: string|null, gap: bool} */
    public function context(User $user, string $month, int|string|null $region = null): array
    {
        $regionId = $this->scope->regionFor($user, $region);
        $uploads = $regionId ? $this->facts->liveMonths($regionId) : [];
        $earlier = array_filter($uploads, fn (string $key) => $key < $month, ARRAY_FILTER_USE_KEY);
        $previousMonth = array_key_first($earlier);

        return [
            'region_id' => $regionId,
            'month' => $month,
            'upload_id' => $uploads[$month] ?? null,
            'previous_upload_id' => $previousMonth ? $earlier[$previousMonth] : null,
            'previous_month' => $previousMonth,
            'earlier_upload_ids' => array_values($earlier),
            'first_month' => array_key_last($uploads),
            'gap' => $previousMonth !== null && Period::fromKey($previousMonth)->addMonth()->format('Y-m') !== $month,
        ];
    }
}
