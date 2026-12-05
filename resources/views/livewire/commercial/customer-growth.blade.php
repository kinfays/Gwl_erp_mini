@php
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $label = fn ($key) => $key ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) : '';
    $monthLabel = $label($context['month']);
    $sortHeader = function (string $column, string $text) use ($sort, $dir) {
        $arrow = $sort === $column ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';

        return '<button type="button" class="btn btn-ghost btn-sm" wire:click="sortBy(\''.$column.'\')" aria-label="Sort by '.e($text).'">'.e($text).$arrow.'</button>';
    };
    $accountHeader = function (string $column, string $text) use ($accountSort, $accountDir) {
        $arrow = $accountSort === $column ? ($accountDir === 'asc' ? ' ▲' : ' ▼') : '';

        return '<button type="button" class="btn btn-ghost btn-sm" wire:click="sortAccountsBy(\''.$column.'\')" aria-label="Sort by '.e($text).'">'.e($text).$arrow.'</button>';
    };
@endphp
<div>
    @assets
        @vite('resources/js/charts.js')
    @endassets

    <x-ui.page-header title="Customer growth" :description="'New, disconnected and reconnected customers and the customer base'.($monthLabel ? ', '.$monthLabel : '').'.'">
        @if ($list && $canExport)
            <x-slot:actions>
                <x-ui.button :href="route('commercial.export', array_filter(['report' => 'new_customers', 'format' => 'xlsx', 'month' => $context['month'], 'segment' => $segment, 'district' => $district, 'window' => $window, 'search' => $search, 'region' => $picksRegion ? $regionId : null]))" file="xlsx">New customers to Excel</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar')

        @if (! $summary || ! $summary['total'])
            <x-ui.empty-state icon="users" title="No month has been uploaded yet." />
        @else
            @php $t = $summary['total']; @endphp
            @if ($summary['baseline'])
                <x-ui.alert tone="info" role="status" class="dash-row">{{ $monthLabel }} is the first month uploaded for this region: it is the starting point, so it has no new, disconnected or reconnected customers yet (the disconnected accounts now are shown). Growth needs one more month.</x-ui.alert>
            @elseif ($summary['gap'])
                <x-ui.alert tone="warning" role="status" class="dash-row">The month before {{ $monthLabel }} was not uploaded, so these figures cover everything since {{ $label($summary['previous_month']) }}.</x-ui.alert>
            @endif

            <div class="ui-stat-grid dash-row">
                <x-ui.stat-tile label="New customers" :value="$summary['baseline'] ? '-' : number_format($t['new'])" icon="users" tone="success" :meta="$summary['baseline'] ? 'Needs one more month' : number_format($t['new_paid_count']).' of them paid something'" />
                <x-ui.stat-tile label="Disconnected" :value="$summary['baseline'] ? '-' : number_format($t['disconnected'])" icon="trending-down" tone="danger" meta="Connected last month, disconnected now" />
                <x-ui.stat-tile label="Reconnected" :value="$summary['baseline'] ? '-' : number_format($t['reconnected'])" icon="refresh-cw" tone="success" meta="Disconnected last month, connected now" />
                <x-ui.stat-tile label="Disconnected accounts now" :value="number_format($t['disconnected_now'])" icon="wallet" :meta="'Owing GH¢ '.$money($t['disconnected_owed'])" />
                <x-ui.stat-tile label="Customer base" :value="number_format($t['accounts'])" icon="map-pin" :meta="number_format($t['billed']).' billed this month'" />
            </div>

            @if (! $summary['baseline'] && $summary['missing'] > 0)
                <p class="cell-muted dash-row">{{ number_format($summary['missing']) }} {{ $summary['missing'] === 1 ? 'account' : 'accounts' }} of last month {{ $summary['missing'] === 1 ? 'is' : 'are' }} not in this file; check the upload. <button type="button" class="link" wire:click="$set('accounts', 'missing')">See {{ $summary['missing'] === 1 ? 'it' : 'them' }}</button>.</p>
            @endif

            <div class="grid gap-4 lg:grid-cols-3 dash-row">
                <x-ui.card title="By district" :padded="false" class="lg:col-span-2">
                    <x-ui.table :label="'Customer growth by district, '.$monthLabel" :sticky="false">
                        <x-slot:head>
                            <tr>
                                <th scope="col">District</th>
                                <th scope="col" class="num">New</th>
                                <th scope="col" class="num">Disconnected</th>
                                <th scope="col" class="num">Reconnected</th>
                                <th scope="col" class="num">Net change</th>
                                <th scope="col" class="num">Customers</th>
                                <th scope="col" class="num">Billed</th>
                                <th scope="col" class="num">Disconnected now</th>
                                <th scope="col" class="num">Disconnected, Total Arrears (GH¢)</th>
                                <th scope="col" class="num">New: billed (GH¢)</th>
                                <th scope="col" class="num">New: paid (GH¢)</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($summary['districts'], count($summary['districts']) > 1 ? [$t] : []) as $row)
                            <tr @class(['font-semibold' => ($row['name'] ?? '') === 'Total'])>
                                <th scope="row">{{ $row['name'] }}</th>
                                @if ($summary['baseline'])
                                    <td class="num cell-muted" colspan="4">Needs one more month</td>
                                @else
                                    <td class="num">{{ number_format($row['new']) }}</td>
                                    <td class="num">{{ number_format($row['disconnected']) }}</td>
                                    <td class="num">{{ number_format($row['reconnected']) }}</td>
                                    <td class="num">{{ ($row['net'] > 0 ? '+' : '').number_format($row['net']) }}</td>
                                @endif
                                <td class="num">{{ number_format($row['accounts']) }}</td>
                                <td class="num">{{ number_format($row['billed']) }}</td>
                                <td class="num">{{ number_format($row['disconnected_now']) }}</td>
                                <td class="num">{{ $money($row['disconnected_owed']) }}</td>
                                <td class="num">{{ $summary['baseline'] ? '-' : $money($row['new_billing']) }}</td>
                                <td class="num">{{ $summary['baseline'] ? '-' : $money($row['new_collection']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>

                <x-ui.card title="New, disconnected and reconnected, month by month" wire:key="growth-chart-{{ $segment }}-{{ $district }}">
                    @php $points = collect($series)->reject(fn ($p) => $p['baseline']); @endphp
                    <x-ui.chart type="bar" label="New, disconnected and reconnected customers by month" :labels="$points->map(fn ($p) => \App\Services\Commercial\Period::fromKey($p['month'])->format('M y'))->values()->all()"
                        :series="[['label' => 'New', 'data' => $points->pluck('new')->values()->all(), 'color' => 'success'], ['label' => 'Disconnected', 'data' => $points->pluck('disconnected')->values()->all(), 'color' => 'danger'], ['label' => 'Reconnected', 'data' => $points->pluck('reconnected')->values()->all(), 'color' => 'series-1']]" :height="240" empty-text="Needs one more uploaded month." />
                </x-ui.card>
            </div>

            @if (! $summary['baseline'])
                <x-ui.card title="By route" :padded="false" class="dash-row">
                    <x-ui.table :label="'Customer growth by route, '.$monthLabel" dense>
                        <x-slot:head>
                            <tr><th scope="col">Route</th><th scope="col" class="num">New</th><th scope="col" class="num">Disconnected</th><th scope="col" class="num">Reconnected</th><th scope="col" class="num">Net</th><th scope="col" class="num">Customers</th></tr>
                        </x-slot:head>
                        @foreach (collect($summary['routes'])->filter(fn ($r) => $r['new'] + $r['disconnected'] + $r['reconnected'] > 0) as $route)
                            <tr>
                                <th scope="row">{{ $route['district_name'] }} {{ $route['route_code'] }}</th>
                                <td class="num">{{ number_format($route['new']) }}</td>
                                <td class="num">{{ number_format($route['disconnected']) }}</td>
                                <td class="num">{{ number_format($route['reconnected']) }}</td>
                                <td class="num">{{ ($route['net'] > 0 ? '+' : '').number_format($route['net']) }}</td>
                                <td class="num">{{ number_format($route['accounts']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>
            @endif

            <x-ui.card title="New customers" :padded="false" class="dash-row">
                <div class="p-4 com-toolbar">
                    @if ($districtChoices->count() > 1)
                        <x-ui.select label="District" wire:model.live="district">
                            <option value="">Every district</option>
                            @foreach ($districtChoices as $choice)
                                <option value="{{ $choice->id }}">{{ $choice->district_name }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif
                    <x-ui.select label="First seen" wire:model.live="window">
                        @foreach ($windows as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input label="Find a customer" wire:model.live.debounce.400ms="search" placeholder="Account number or name" icon="search" />
                </div>
                <x-ui.table label="New customers" pin-first>
                    <x-slot:head>
                        <tr>
                            <th scope="col">{!! $sortHeader('account_no', 'Account') !!}</th>
                            <th scope="col">{!! $sortHeader('account_name', 'Name') !!}</th>
                            <th scope="col">{!! $sortHeader('route_code', 'Route') !!}</th>
                            <th scope="col">Category</th>
                            <th scope="col">{!! $sortHeader('first_month', 'First month') !!}</th>
                            <th scope="col" class="num">{!! $sortHeader('billed', 'Billed so far (GH¢)') !!}</th>
                            <th scope="col" class="num">{!! $sortHeader('paid', 'Paid so far (GH¢)') !!}</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($list['rows'] as $row)
                        <tr wire:key="new-{{ $row['account_no'] }}">
                            <th scope="row">{{ $row['account_no'] }}</th>
                            <td>{{ $row['account_name'] }}</td>
                            <td class="nowrap">{{ $districtNames[$row['district_id']] ?? '' }} {{ $row['route_code'] }}</td>
                            <td>{{ $row['category_label'] }}</td>
                            <td>{{ $label($row['first_month']) }}</td>
                            <td class="num">{{ $row['not_yet_billed'] ? 'New, not yet billed' : $money($row['billed']) }}</td>
                            <td class="num">{{ $money($row['paid']) }}</td>
                        </tr>
                    @empty
                        <x-ui.empty-row :colspan="7" icon="users" :title="$list['baseline'] && $window === 'month' ? 'The first uploaded month has no new customers.' : 'No new customers here.'" />
                    @endforelse
                </x-ui.table>
                <div class="p-4">{{ $list['page']->links() }}</div>
            </x-ui.card>

            <x-ui.card title="Disconnected, reconnected and missing accounts" :padded="false" class="dash-row" wire:key="growth-accounts">
                <x-slot:actions>
                    @if ($accountList && $canExport && ! $accountList['baseline'])
                        <x-ui.button :href="route('commercial.export', array_filter(['report' => 'growth_accounts', 'format' => 'xlsx', 'month' => $context['month'], 'segment' => $segment, 'district' => $district, 'list' => $accounts, 'search' => $accountSearch, 'region' => $picksRegion ? $regionId : null]))" file="xlsx">Excel</x-ui.button>
                    @endif
                </x-slot:actions>
                <div class="p-4 com-toolbar">
                    <x-ui.select label="Which accounts" wire:model.live="accounts">
                        @foreach ($accountLists as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input label="Find an account" wire:model.live.debounce.400ms="accountSearch" placeholder="Account number or name" icon="search" />
                </div>
                <x-ui.table :label="$accountLists[$accounts]" pin-first>
                    <x-slot:head>
                        <tr>
                            <th scope="col">{!! $accountHeader('account_no', 'Account') !!}</th>
                            <th scope="col">{!! $accountHeader('account_name', 'Name') !!}</th>
                            <th scope="col">{!! $accountHeader('route_code', 'Route') !!}</th>
                            <th scope="col">Category</th>
                            <th scope="col">Status last month</th>
                            <th scope="col">Status now</th>
                            <th scope="col" class="num">{!! $accountHeader('owed', 'Owed (GH¢)') !!}</th>
                            <th scope="col">{!! $accountHeader('last_pay_date', 'Last payment') !!}</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($accountList['rows'] ?? [] as $row)
                        <tr wire:key="acc-{{ $accounts }}-{{ $row['account_no'] }}">
                            <th scope="row">{{ $row['account_no'] }}</th>
                            <td>{{ $row['account_name'] }}</td>
                            <td class="nowrap">{{ $districtNames[$row['district_id']] ?? '' }} {{ $row['route_code'] }}</td>
                            <td>{{ $row['category_label'] }}</td>
                            <td>{{ $row['status_before'] }}</td>
                            <td>{{ $row['status_now'] }}</td>
                            <td class="num">{{ $money($row['owed']) }}</td>
                            <td>{{ $row['last_pay_date'] ?? 'Never' }}</td>
                        </tr>
                    @empty
                        <x-ui.empty-row :colspan="8" icon="users" :title="($accountList['baseline'] ?? true) ? 'The first uploaded month has nothing to compare with.' : 'No accounts here.'" />
                    @endforelse
                </x-ui.table>
                @if ($accountList)
                    <div class="p-4">{{ $accountList['page']->links() }}</div>
                @endif
            </x-ui.card>

            <p class="cell-muted">A customer is followed by account number from month to month, even when their route or district changes, and is never removed. New = in no earlier uploaded month of the region (and nothing else, even when it arrives disconnected). Disconnected = connected in the previous uploaded month and disconnected now; reconnected = disconnected in the previous uploaded month and connected now. Disconnected means the status DISC or DISN. Net change = new + reconnected - disconnected. An account of last month that is missing from this file is a check on the upload, never a disconnection.</p>
        @endif
    @endif
</div>
