{{--
    Commercial > Overview, Breakdown tab: one month by account status, bill status, consumption band and the top 10 routes.
    Everything comes from BreakdownService's payload ($breakdown); this view only lays it out (Format only writes a figure).
    No account name or number is shown here.
--}}
@assets
    @vite('resources/js/charts.js')
@endassets
@php
    $fmt = \App\Services\Commercial\Format::class;
    $V = \App\Services\Commercial\Vocabulary::class;
    $b = $breakdown;
    $money = fn ($pesewas) => $fmt::cell('billing', $pesewas);
    $tipArrears = ['text' => $V::TOTAL_ARREARS_INFO];
    $tipClosing = ['text' => $V::CLOSING_BALANCE_INFO];
    $keyBase = $b ? $b['month'].'-'.$b['segment'].'-'.($b['district_id'] ?? 'all') : 'none';
@endphp

<x-ui.page-header title="Commercial overview" :description="$b ? 'Breakdown of '.$b['place'].', '.$b['month_label'].' ('.$b['segment_label'].').' : 'Where the arrears sit, how the bills were made, how much water customers use and the routes that owe most.'">
    <x-slot:actions>
        @include('livewire.commercial.partials.overview-tabs')
        @if ($b && $canExport)
            @php $exportParams = array_filter(['report' => 'balances', 'month' => $b['month'], 'segment' => $b['segment'], 'district' => $b['district_id'], 'region' => $picksRegion ? $regionId : null]); @endphp
            <x-ui.button :href="route('commercial.export', $exportParams + ['format' => 'xlsx'])" file="xlsx">Excel</x-ui.button>
            <x-ui.button :href="route('commercial.export', $exportParams + ['format' => 'pdf'])" file="pdf">PDF</x-ui.button>
        @endif
    </x-slot:actions>
</x-ui.page-header>

@include('livewire.commercial.partials.reach-notice')

@if ($hasReach)
    @include('livewire.commercial.partials.toolbar', ['toolbarExtra' => 'livewire.commercial.partials.district-select'])

    @if (! $b)
        <x-ui.empty-state icon="upload" title="No month has been uploaded yet." description="The regional office uploads the billing system's Detailed Billing Report every month; the breakdown appears once a month is published.">
            @if ($mayUpload)
                <x-ui.button :href="route('commercial.uploads')" variant="primary" icon="upload">Upload a month</x-ui.button>
            @endif
        </x-ui.empty-state>
    @else
        @include('livewire.commercial.partials.partial-collection', ['partialCollection' => $b['collection_partial']])

        @if (! $b['has_customers'])
            <x-ui.alert tone="info" role="status" class="dash-row" title="No customer rows for this month">
                The customer rows of {{ $b['month_label'] }} are not kept (customer rows are kept for {{ (int) config('gwl.commercial_customer_months_keep', 36) }} months), or this group has no customers, so the account status, bill status and consumption breakdowns cannot be shown. The routes below come from the monthly figures, which are kept.
            </x-ui.alert>
        @else
            {{-- A. Account status: where the arrears sit. --}}
            @php $a = $b['statuses']; @endphp
            <x-ui.card title="Account status: where the arrears sit" :description="$b['place'].', '.$b['month_label']" class="dash-row" wire:key="bd-status-{{ $keyBase }}">
                <p class="dash-row"><strong>{{ $a['sentence'] }}</strong></p>
                <div class="grid gap-4 lg:grid-cols-2">
                    <x-ui.table :label="'Account status, '.$b['month_label']" :sticky="false" dense>
                        <x-slot:head>
                            <tr>
                                <th scope="col">Account status</th>
                                <th scope="col" class="num">Accounts</th>
                                <th scope="col" class="num">Billing (GH¢)</th>
                                <th scope="col" class="num">Collection (GH¢)</th>
                                <th scope="col" class="num">Collection ratio</th>
                                <th scope="col" class="num">{{ $V::TOTAL_ARREARS }} (GH¢) @include('livewire.commercial.partials.info-tip', $tipArrears)</th>
                                <th scope="col" class="num">Closing balance (GH¢) @include('livewire.commercial.partials.info-tip', $tipClosing)</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($a['rows'], [$a['total'] + ['key' => 'total', 'label' => 'Total', 'is_total' => true, 'disconnected' => false]]) as $row)
                            <tr wire:key="bd-status-row-{{ $row['key'] }}" @class(['com-report-total' => $row['is_total'] ?? false])>
                                <th scope="row">{{ $row['label'] }} @if ($row['disconnected']) <x-ui.badge tone="danger">disconnected</x-ui.badge> @endif</th>
                                <td class="num">{{ $fmt::count($row['accounts']) }}</td>
                                <td class="num">{{ $money($row['billing']) }}</td>
                                <td class="num">{{ $money($row['collection']) }}</td>
                                <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                                <td class="num">{{ $money($row['arrears']) }}</td>
                                <td class="num">{{ $money($row['closing']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                    <x-ui.chart type="hbar" :label="$V::TOTAL_ARREARS.' by account status (GH¢)'" unit="GHS"
                        :labels="$a['chart']['labels']" :series="[['label' => $V::TOTAL_ARREARS, 'data' => $a['chart']['values'], 'color' => 'danger']]"
                        :value-labels="$a['chart']['value_labels']" :height="max(180, 34 * count($a['chart']['labels']) + 40)" />
                </div>
            </x-ui.card>

            {{-- B. Bill status: how the current bills were produced. --}}
            @php $bs = $b['bills']; @endphp
            <x-ui.card title="Bill status: how the current bills were produced" :description="$b['place'].', '.$b['month_label']" class="dash-row" wire:key="bd-bill-{{ $keyBase }}">
                <p class="dash-row"><strong>{{ $bs['sentence'] }}</strong></p>
                <div class="grid gap-4 lg:grid-cols-2">
                    <x-ui.table :label="'Bill status, '.$b['month_label']" :sticky="false" dense>
                        <x-slot:head>
                            <tr>
                                <th scope="col">Bill status</th>
                                <th scope="col" class="num">Accounts</th>
                                <th scope="col" class="num">Billing (GH¢)</th>
                                <th scope="col" class="num">Collection (GH¢)</th>
                                <th scope="col" class="num">Collection ratio</th>
                                <th scope="col" class="num">{{ $V::TOTAL_ARREARS }} (GH¢) @include('livewire.commercial.partials.info-tip', $tipArrears)</th>
                                <th scope="col" class="num">Closing balance (GH¢) @include('livewire.commercial.partials.info-tip', $tipClosing)</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($bs['rows'], [$bs['total'] + ['key' => 'total', 'label' => 'Total', 'info' => null, 'is_total' => true]]) as $row)
                            <tr wire:key="bd-bill-row-{{ $row['key'] }}" @class(['com-report-total' => $row['is_total'] ?? false])>
                                <th scope="row">{{ $row['label'] }} @if ($row['info']) @include('livewire.commercial.partials.info-tip', ['text' => $row['info']]) @endif</th>
                                <td class="num">{{ $fmt::count($row['accounts']) }}</td>
                                <td class="num">{{ $money($row['billing']) }}</td>
                                <td class="num">{{ $money($row['collection']) }}</td>
                                <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                                <td class="num">{{ $money($row['arrears']) }}</td>
                                <td class="num">{{ $money($row['closing']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                    <x-ui.chart type="doughnut" label="Accounts by bill status" :center="true" :center-text="$bs['chart']['center']" :center-caption="$bs['chart']['center_caption']"
                        :labels="$bs['chart']['labels']" :series="[['label' => 'Accounts', 'data' => $bs['chart']['values']]]"
                        :value-labels="$bs['chart']['texts']" :height="240" />
                </div>
            </x-ui.card>

            {{-- C. Consumption profile: usage bands per account. --}}
            @php $c = $b['bands']; @endphp
            <x-ui.card title="Consumption profile: usage bands per account" :description="$b['place'].', '.$b['month_label'].'. A band is above the edge before it and up to its own (m³ of consumption).'" class="dash-row" wire:key="bd-bands-{{ $keyBase }}">
                <p class="dash-row"><strong>{{ $c['sentence'] }}</strong></p>
                @if ($c['no_charge_sentence'])
                    <p class="cell-muted dash-row">{{ $c['no_charge_sentence'] }}</p>
                @endif
                <div class="grid gap-4 lg:grid-cols-2">
                    <x-ui.table :label="'Consumption bands, '.$b['month_label']" :sticky="false" dense>
                        <x-slot:head>
                            <tr>
                                <th scope="col">Consumption band (m³)</th>
                                <th scope="col" class="num">Accounts</th>
                                <th scope="col" class="num">% of accounts</th>
                                <th scope="col" class="num">Water charge (GH¢)</th>
                                <th scope="col" class="num">% of water charge</th>
                                <th scope="col" class="num">Average charge per account (GH¢)</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($c['rows'], [$c['total'] + ['key' => 'total', 'label' => 'Total', 'is_total' => true]]) as $row)
                            <tr wire:key="bd-band-row-{{ $row['key'] }}" @class(['com-report-total' => $row['is_total'] ?? false])>
                                <th scope="row">{{ $row['label'] }}</th>
                                <td class="num">{{ $fmt::count($row['accounts']) }}</td>
                                <td class="num">{{ $fmt::percent($row['accounts_share']) }}</td>
                                <td class="num">{{ $money($row['charge']) }}</td>
                                <td class="num">{{ $fmt::percent($row['charge_share']) }}</td>
                                <td class="num">{{ $money($row['average']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                    <x-ui.chart type="bar" label="Accounts by consumption band (m³)" :labels="$c['chart']['labels']"
                        :series="[['label' => 'Accounts', 'data' => $c['chart']['values']]]" :value-labels="$c['chart']['value_labels']" :height="260" />
                </div>
            </x-ui.card>
        @endif

        {{-- D. Top 10 routes by Total Arrears (route facts; a route is always district + code). --}}
        @php $r = $b['routes']; @endphp
        <x-ui.card :title="'Top '.\App\Services\Commercial\BreakdownService::TOP_ROUTES.' routes by '.$V::TOTAL_ARREARS" :description="$b['place'].', '.$b['month_label'].'. A route is the district and its code.'" class="dash-row" wire:key="bd-routes-{{ $keyBase }}">
            <p class="dash-row"><strong>{{ $r['sentence'] }}</strong></p>
            <div class="grid gap-4 lg:grid-cols-2">
                <x-ui.table :label="'Top routes by '.$V::TOTAL_ARREARS.', '.$b['month_label']" :sticky="false" dense>
                    <x-slot:head>
                        <tr>
                            <th scope="col">Route</th>
                            <th scope="col" class="num">Accounts</th>
                            <th scope="col" class="num">Billing (GH¢)</th>
                            <th scope="col" class="num">Collection (GH¢)</th>
                            <th scope="col" class="num">Collection ratio</th>
                            <th scope="col" class="num">{{ $V::TOTAL_ARREARS }} (GH¢) @include('livewire.commercial.partials.info-tip', $tipArrears)</th>
                            <th scope="col" class="num">Closing balance (GH¢) @include('livewire.commercial.partials.info-tip', $tipClosing)</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($r['rows'] as $row)
                        <tr wire:key="bd-route-{{ $row['district_id'] }}-{{ $row['route_code'] }}">
                            <th scope="row"><a class="link" href="{{ route('commercial.district', array_filter(['district' => $row['district_id'], 'month' => $b['month'], 'segment' => $b['segment'] === 'private' ? null : $b['segment'], 'search' => $row['route_code']])) }}">{{ $row['label'] }}</a></th>
                            <td class="num">{{ $fmt::count($row['accounts']) }}</td>
                            <td class="num">{{ $money($row['billing']) }}</td>
                            <td class="num">{{ $money($row['collection']) }}</td>
                            <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                            <td class="num">{{ $money($row['arrears']) }}</td>
                            <td class="num">{{ $money($row['closing']) }}</td>
                        </tr>
                    @empty
                        <x-ui.empty-row :colspan="7" icon="search" title="No route has figures this month." />
                    @endforelse
                    @if ($r['rows'] !== [])
                        @foreach ([['Top '.count($r['rows']).' routes', $r['top_total']], ['All routes ('.number_format($r['route_count']).')', $r['all_total']]] as [$label, $row])
                            <tr class="com-report-total">
                                <th scope="row">{{ $label }}</th>
                                <td class="num">{{ $fmt::count($row['accounts']) }}</td>
                                <td class="num">{{ $money($row['billing']) }}</td>
                                <td class="num">{{ $money($row['collection']) }}</td>
                                <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                                <td class="num">{{ $money($row['arrears']) }}</td>
                                <td class="num">{{ $money($row['closing']) }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <th scope="row">Share of the top {{ count($r['rows']) }}</th>
                            <td colspan="4"></td>
                            <td class="num">{{ $fmt::percent($r['top_share']) }}</td>
                            <td></td>
                        </tr>
                    @endif
                </x-ui.table>
                @if ($r['rows'] !== [])
                    <x-ui.chart type="hbar" :label="'Top '.count($r['rows']).' routes by '.$V::TOTAL_ARREARS.' (GH¢)'" unit="GHS"
                        :labels="$r['chart']['labels']" :series="[['label' => $V::TOTAL_ARREARS, 'data' => $r['chart']['values'], 'color' => 'danger']]"
                        :value-labels="$r['chart']['value_labels']" :height="max(180, 34 * count($r['chart']['labels']) + 40)" />
                @endif
            </div>
        </x-ui.card>

        <x-ui.card title="How these figures are worked out" class="dash-row">
            <ul class="list-disc pl-5 cell-muted">
                <li><strong>Collection</strong> is Total Payments (Paid This Month + Prev Month Payment + Offset Payment); the collection ratio is collection / billing, "-" when nothing was billed.</li>
                <li><strong>{{ $V::TOTAL_ARREARS }}</strong>: {{ $V::TOTAL_ARREARS_INFO }}</li>
                <li><strong>Closing balance</strong>: {{ $V::CLOSING_BALANCE_INFO }}</li>
                <li>Each Total row adds up the same customers; "Other" holds every account whose status is blank or not one of the billing system's codes, so nothing is left out.</li>
                <li>{{ $b['segment'] === 'all' ? 'All is Private + Government (MDAs).' : $b['segment_label'].' customers only.' }} A category that is not counted is never included.</li>
            </ul>
        </x-ui.card>
    @endif
@endif
