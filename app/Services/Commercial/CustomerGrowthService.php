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
 * The ONLY place for customer growth (docs/23-module-commercial.md section 8), from com_customer_months of LIVE uploads, read
 * through CommercialScope::customers() (same reach as the debtors, counted groups only; never in the rankings). Customers are
 * never removed: a customer who stops is DISCONNECTED and may later be RECONNECTED, read from the account Status of the rows
 * (the stored is_disconnected, from Vocabulary::DISCONNECTED_STATUSES: DISC or DISN), never from an account being absent.
 *
 *  - An account is its account number across months (its route or district may change; history follows the account).
 *  - New = in this month's live upload and in NO earlier live upload of the same region (and nothing else, even if it arrives
 *    already disconnected).
 *  - Disconnected this month = in the previous uploaded month with a status that was NOT disconnected, disconnected now.
 *  - Reconnected this month = disconnected in the previous uploaded month, not disconnected now.
 *  - Disconnected accounts now (the stock) and their owed balance (balances above zero; a credit is never netted).
 *  - Net change = new + reconnected - disconnected.
 *  - Data check, never a disconnection: accounts of the previous uploaded month that are missing from this month's file.
 *  - The region's first upload is the baseline: no flow figure ("needs one more month"), only the stock. When an uploaded month
 *    is missing in between, this month's figures cover the gap (said on screen).
 *  - Every figure is counted in the district (and route) the account is in THIS month; a missing account where it was.
 * A replaced upload simply stops being live, so every later month is worked out again from what is live now. Customer rows
 * older than gwl.commercial_customer_months_keep months are pruned: an account last seen before that would count as new again.
 * Audit rows and logs never hold an account or a name.
 */
class CustomerGrowthService
{
    public const WINDOWS = ['month' => 'This month', '3m' => 'Last 3 months', '6m' => 'Last 6 months', 'year' => 'This year'];

    public const SORTS = ['first_month', 'account_no', 'account_name', 'route_code', 'billed', 'paid'];

    /** The lists behind the numbers (account, name, route, category, status last month and now, owed balance, last payment). */
    public const ACCOUNT_LISTS = [
        'disconnected' => 'Disconnected this month',
        'reconnected' => 'Reconnected this month',
        'missing' => 'Accounts of last month not in this file',
    ];

    public const ACCOUNT_SORTS = ['account_no', 'account_name', 'route_code', 'owed', 'last_pay_date'];

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
    ) {}

    /**
     * Per district, for one month: new, disconnected, reconnected, net change, the customer base (accounts, billed accounts), the
     * disconnected accounts now and their owed balance, what the new customers were billed and paid (and how many paid
     * anything), and the accounts of last month missing from this file (a data check).
     */
    public function month(User $user, string $month, string $segment, ?int $districtId = null, int|string|null $region = null): array
    {
        $ctx = $this->context($user, $month, $region);
        $segment = Vocabulary::segment($segment);
        $empty = ['month' => $month, 'baseline' => true, 'gap' => false, 'previous_month' => null, 'districts' => [], 'total' => null, 'routes' => [], 'missing' => 0];

        if (! $ctx['upload_id']) {
            return $empty;
        }

        $key = 'commercial:growth:v2:'.md5($this->scope->keyFor($user).'|'.$ctx['region_id'].'|'.$month.'|'.$segment.'|'.$districtId.'|'.CommercialBooksVersion::fingerprint([$ctx['region_id']]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), function () use ($user, $ctx, $segment, $districtId, $month) {
            $names = $this->scope->districts($user)->pluck('district_name', 'districts.id')->all();
            $baseline = $ctx['previous_upload_id'] === null;
            $rows = [];
            $routes = [];
            $blank = ['new' => 0, 'reconnected' => 0, 'disconnected' => 0, 'accounts' => 0, 'billed' => 0, 'disconnected_now' => 0, 'disconnected_owed' => 0,
                'new_billing' => 0, 'new_collection' => 0, 'new_paid_count' => 0, 'new_not_billed' => 0, 'missing' => 0];
            $add = function (int $d, string $r, array $values) use (&$rows, &$routes, $blank): void {
                $rows[$d] ??= $blank;
                $routes[$d.'|'.$r] ??= $blank + ['district_id' => $d, 'route_code' => $r];

                foreach ($values as $k => $v) {
                    $rows[$d][$k] += (int) $v;
                    $routes[$d.'|'.$r][$k] += (int) $v;
                }
            };
            $group = 'com_customer_months.district_id as d, com_customer_months.route_code as r';
            $by = ['com_customer_months.district_id', 'com_customer_months.route_code'];

            // The base this month (accounts, billed accounts) and the stock of disconnected accounts with what they owe.
            foreach ($this->current($user, $ctx, $segment, $districtId)->toBase()
                ->selectRaw($group.', COUNT(*) as n, SUM(CASE WHEN com_customer_months.month_total > 0 THEN 1 ELSE 0 END) as b,'
                    .' SUM(CASE WHEN com_customer_months.is_disconnected = 1 THEN 1 ELSE 0 END) as dn,'
                    .' SUM(CASE WHEN com_customer_months.is_disconnected = 1 AND com_customer_months.balance_due > 0 THEN com_customer_months.balance_due ELSE 0 END) as owed')
                ->groupBy($by)->get() as $g) {
                $add((int) $g->d, (string) $g->r, ['accounts' => $g->n, 'billed' => $g->b, 'disconnected_now' => $g->dn, 'disconnected_owed' => $g->owed]);
            }

            if (! $baseline) {
                $new = $this->current($user, $ctx, $segment, $districtId);
                $this->whereNew($new, $ctx);

                foreach ($new->toBase()
                    ->selectRaw($group.', COUNT(*) as n, SUM(com_customer_months.month_total) as billing, SUM('.CommercialKpiService::totalPaymentsSql().') as paid, SUM(CASE WHEN '.CommercialKpiService::totalPaymentsSql().' > 0 THEN 1 ELSE 0 END) as payers, SUM(CASE WHEN com_customer_months.month_total <= 0 THEN 1 ELSE 0 END) as unbilled')
                    ->groupBy($by)->get() as $g) {
                    $add((int) $g->d, (string) $g->r, ['new' => $g->n, 'new_billing' => $g->billing, 'new_collection' => $g->paid, 'new_paid_count' => $g->payers, 'new_not_billed' => $g->unbilled]);
                }

                foreach (['disconnected', 'reconnected'] as $move) {
                    $query = $this->current($user, $ctx, $segment, $districtId);
                    $this->whereMoved($query, $ctx, $move);

                    foreach ($query->toBase()->selectRaw($group.', COUNT(*) as n')->groupBy($by)->get() as $g) {
                        $add((int) $g->d, (string) $g->r, [$move => $g->n]);
                    }
                }

                // The data check: last month's accounts not in this file (where they were last month). Never a disconnection.
                foreach ($this->missingQuery($user, $ctx, $segment, $districtId)->toBase()->selectRaw($group.', COUNT(*) as n')->groupBy($by)->get() as $g) {
                    $add((int) $g->d, (string) $g->r, ['missing' => $g->n]);
                }
            }

            $out = [];
            $total = $blank;

            foreach ($rows as $d => $row) {
                $row['net'] = $this->net($row);
                $out[] = ['district_id' => $d, 'name' => $names[$d] ?? 'District'] + $row;

                foreach ($blank as $k => $v) {
                    $total[$k] += $row[$k];
                }
            }

            usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));
            $total['net'] = $this->net($total);

            $routeRows = array_values(array_map(fn ($r) => $r + ['net' => $this->net($r)], $routes));
            usort($routeRows, fn ($a, $b) => [$names[$a['district_id']] ?? '', $a['route_code']] <=> [$names[$b['district_id']] ?? '', $b['route_code']]);

            return [
                'month' => $month,
                'baseline' => $baseline,
                'gap' => $ctx['gap'],
                'previous_month' => $ctx['previous_month'],
                'districts' => $out,
                'total' => ['name' => 'Total'] + $total,
                'routes' => array_map(fn ($r) => $r + ['district_name' => $names[$r['district_id']] ?? ''], $routeRows),
                'missing' => $total['missing'],
            ];
        });
    }

    /** Net change = new + reconnected - disconnected. */
    public function net(array $row): int
    {
        return (int) $row['new'] + (int) $row['reconnected'] - (int) $row['disconnected'];
    }

    /**
     * New, disconnected and reconnected by month for every uploaded month of the region (the chart), oldest first.
     *
     * @return list<array{month: string, baseline: bool, gap: bool, new: int, disconnected: int, reconnected: int, net: int, accounts: int, disconnected_now: int}>
     */
    public function series(User $user, string $segment, ?int $districtId = null, int|string|null $region = null, int $limit = 24): array
    {
        $regionId = $this->scope->regionFor($user, $region);
        $months = $regionId ? array_reverse(array_slice(array_keys($this->facts->liveMonths($regionId)), 0, $limit)) : [];
        $series = [];

        foreach ($months as $month) {
            $m = $this->month($user, $month, $segment, $districtId, $region);
            $series[] = ['month' => $month, 'baseline' => $m['baseline'], 'gap' => $m['gap']] + array_intersect_key($m['total'] ?? [], array_flip(['new', 'disconnected', 'reconnected', 'net', 'accounts', 'disconnected_now']));
        }

        return $series;
    }

    /**
     * A list behind the numbers: the accounts disconnected or reconnected this month, or last month's accounts not in this file
     * (account, name, route, category, status last month and now, owed balance, last payment), searchable and sortable.
     *
     * @return array{page: LengthAwarePaginator, rows: list<array>, baseline: bool}
     */
    public function accounts(User $user, string $month, string $segment, ?int $districtId, string $list, string $search, string $sort, string $dir, int $page, int $perPage = 25, int|string|null $region = null, string $pageName = 'page'): array
    {
        $ctx = $this->context($user, $month, $region);
        $query = $this->accountsQuery($user, $ctx, $segment, $districtId, $list, $search);
        $sort = in_array($sort, self::ACCOUNT_SORTS, true) ? $sort : 'owed';
        $column = $sort === 'owed' ? 'com_customer_months.balance_due' : 'com_customer_months.'.$sort;
        $paginator = $query->orderBy($column, $dir === 'asc' ? 'asc' : 'desc')->orderBy('com_customer_months.account_no')
            ->paginate($perPage, ['*'], $pageName, max(1, $page));

        return ['page' => $paginator, 'rows' => $this->describeAccounts($paginator->getCollection()->all(), $list), 'baseline' => $ctx['previous_upload_id'] === null];
    }

    public function exportAccounts(User $user, string $month, string $segment, ?int $districtId, string $list, string $search, int $cap, int|string|null $region = null): array
    {
        $ctx = $this->context($user, $month, $region);
        $query = $this->accountsQuery($user, $ctx, $segment, $districtId, $list, $search)->orderByDesc('com_customer_months.balance_due')->orderBy('com_customer_months.account_no');
        $count = (clone $query)->count();

        return $count > $cap ? ['count' => $count, 'rows' => []] : ['count' => $count, 'rows' => $this->describeAccounts($query->get()->all(), $list)];
    }

    /** @return Builder<ComCustomerMonth> */
    protected function accountsQuery(User $user, array $ctx, string $segment, ?int $districtId, string $list, string $search): Builder
    {
        $list = array_key_exists($list, self::ACCOUNT_LISTS) ? $list : 'disconnected';
        $segment = Vocabulary::segment($segment);

        if ($ctx['upload_id'] === null || $ctx['previous_upload_id'] === null) {
            return $this->scope->customers($user)->whereRaw('1 = 0');
        }

        if ($list === 'missing') {
            // Last month's row (its status then, what it owed then, its last payment then); there is no row this month.
            $query = $this->missingQuery($user, $ctx, $segment, $districtId)->select('com_customer_months.*');
            $query->selectRaw('NULL as status_now');
        } else {
            $query = $this->current($user, $ctx, $segment, $districtId);
            $this->whereMoved($query, $ctx, $list);
            $query->select('com_customer_months.*')->selectSub(
                DB::table('com_customer_months as prev')->select('prev.account_status')
                    ->whereColumn('prev.account_no', 'com_customer_months.account_no')
                    ->where('prev.upload_id', $ctx['previous_upload_id'])->limit(1),
                'status_before',
            );
        }

        $search = trim($search);

        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("com_customer_months.account_no LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(com_customer_months.account_name) LIKE ? ESCAPE '!'", [mb_strtolower($like)]));
        }

        return $query;
    }

    protected function describeAccounts(array $rows, string $list): array
    {
        return array_map(fn (ComCustomerMonth $row) => [
            'account_no' => (string) $row->account_no,
            'account_name' => (string) $row->account_name,
            'district_id' => (int) $row->district_id,
            'route_code' => (string) $row->route_code,
            'category_label' => Vocabulary::categoryLabel((string) $row->service_category),
            'status_before' => Vocabulary::statusLabel($list === 'missing' ? $row->account_status : $row->getAttribute('status_before')),
            'status_now' => $list === 'missing' ? 'Not in this file' : Vocabulary::statusLabel($row->account_status),
            // Owed = a balance above zero (a credit is shown as nothing owed, never netted).
            'owed' => max(0, (int) $row->balance_due),
            'last_pay_date' => $row->last_pay_date ? substr((string) $row->getRawOriginal('last_pay_date'), 0, 10) : null,
        ], $rows);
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
        CategoryGroups::applyToCustomers($query, Vocabulary::segment($segment));

        if ($districtId) {
            $query->where('com_customer_months.district_id', $districtId);
        }

        // New at that row's month: no earlier live upload of the region has the account.
        $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as earlier')
            ->whereColumn('earlier.account_no', 'com_customer_months.account_no')
            ->whereColumn('earlier.period_month', '<', 'com_customer_months.period_month')
            ->whereIn('earlier.upload_id', array_values($uploads) ?: [0]));

        $live = array_values(array_filter($uploads, fn (string $key) => $key <= $month, ARRAY_FILTER_USE_KEY)) ?: [0];
        $sum = fn (string $expression) => DB::table('com_customer_months as sofar')
            ->selectRaw('COALESCE(SUM('.$expression.'), 0)')
            ->whereColumn('sofar.account_no', 'com_customer_months.account_no')
            ->whereIn('sofar.upload_id', $live);

        $query->select('com_customer_months.*')
            ->selectSub($sum('sofar.month_total'), 'billed_so_far')
            ->selectSub($sum(CommercialKpiService::totalPaymentsSql('sofar')), 'paid_so_far');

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
        CategoryGroups::applyToCustomers($query, $segment);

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

    /**
     * Disconnected (`disconnected`) or reconnected (`reconnected`) this month: the account was in the previous uploaded month
     * with the other state. The state is the stored is_disconnected (Vocabulary::DISCONNECTED_STATUSES, the one list). A new
     * account has no previous row, so it is never either.
     */
    protected function whereMoved(Builder $query, array $ctx, string $move): void
    {
        $now = $move === 'disconnected';

        $query->where('com_customer_months.is_disconnected', $now)
            ->whereExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as prev')
                ->whereColumn('prev.account_no', 'com_customer_months.account_no')
                ->where('prev.upload_id', $ctx['previous_upload_id'])
                ->where('prev.is_disconnected', ! $now));
    }

    /**
     * The data check: the previous uploaded month's rows (in the reach, group and district) whose account is not in this
     * month's file. Never counted as a disconnection.
     *
     * @return Builder<ComCustomerMonth>
     */
    protected function missingQuery(User $user, array $ctx, string $segment, ?int $districtId): Builder
    {
        $query = $this->scope->customers($user)->where('com_customer_months.upload_id', $ctx['previous_upload_id']);
        CategoryGroups::applyToCustomers($query, $segment);

        if ($districtId) {
            $query->where('com_customer_months.district_id', $districtId);
        }

        return $query->whereNotExists(fn (QueryBuilder $sub) => $sub->from('com_customer_months as now_rows')
            ->whereColumn('now_rows.account_no', 'com_customer_months.account_no')
            ->where('now_rows.upload_id', $ctx['upload_id']));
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
