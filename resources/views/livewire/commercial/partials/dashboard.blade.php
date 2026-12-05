{{--
    Commercial > Overview, Dashboard tab: the figures of a report period (From..To). Everything comes from DashboardService's
    payload ($dashboard); this view only lays it out (Format only writes a figure, it never works one out).
--}}
@assets
    @vite('resources/js/charts.js')
@endassets
@php
    $fmt = \App\Services\Commercial\Format::class;
    $d = $dashboard;
    $bandClass = fn (?string $band) => $band ? 'com-heat-'.$band : 'com-heat-none';
@endphp

<x-ui.page-header title="Commercial overview" :description="$d['description'] ?? 'Sales, billing and collection for a period of uploaded months.'">
    <x-slot:actions>
        @include('livewire.commercial.partials.overview-tabs')
        @if ($d && $canExport)
            <x-ui.button :href="route('commercial.export', array_filter(['report' => 'dashboard', 'format' => 'pdf', 'from' => $d['from'], 'to' => $d['to'], 'segment' => $segment, 'district' => $d['district_id'], 'region' => $picksRegion ? $regionId : null]))" file="pdf">PDF</x-ui.button>
        @endif
    </x-slot:actions>
</x-ui.page-header>

@include('livewire.commercial.partials.reach-notice')

@if ($hasReach)
    @include('livewire.commercial.partials.toolbar', ['months' => [], 'periodMonths' => $months, 'toolbarExtra' => 'livewire.commercial.partials.dashboard-period'])

    @if (! $d)
        <x-ui.empty-state icon="upload" title="No month has been uploaded yet." description="The regional office uploads the billing system's Detailed Billing Report every month; the dashboard appears once a month is published.">
            @if ($mayUpload)
                <x-ui.button :href="route('commercial.uploads')" variant="primary" icon="upload">Upload a month</x-ui.button>
            @endif
        </x-ui.empty-state>
    @else
        @foreach (array_filter([$d['capped_text'], $d['skipped_text']]) as $line)
            <x-ui.alert tone="info" role="status" class="dash-row">{{ $line }}</x-ui.alert>
        @endforeach
        @if ($d['collection_partial'])
            <x-ui.alert tone="warning" role="status" class="dash-row">Collection for some months of this period excludes prior-month and offset payments: they were read before those payments were kept. Upload those months again to include them.</x-ui.alert>
        @endif
        @include('livewire.commercial.partials.targets-notice', ['payload' => ['has_targets' => $d['has_targets'], 'targets_set' => $d['targets_set'], 'year' => end($d['years']) ?: substr($d['to'], 0, 4)]])

        {{-- 1. The cards: Customers, Sales, Billing, Collection, Arrears, then the three efficiencies. --}}
        <section class="com-dash-cards dash-row" aria-label="Headline figures for {{ $d['period_label'] }}">
            @foreach ($d['cards'] as $card)
                @php
                    $change = $card['change'];
                    $good = $change !== null && $change != 0 && (($change > 0) === $card['up_is_good']);
                    $value = match ($card['format']) {
                        'percent' => $fmt::percent($card['value']),
                        'count' => $fmt::compact('count', $card['value']),
                        default => $fmt::compact($card['format'], $card['value']),
                    };
                    $full = match ($card['format']) {
                        'percent' => $fmt::percent($card['value']),
                        'count' => $fmt::count($card['value']),
                        default => $fmt::kpi($card['format'], $card['value']),
                    };
                @endphp
                <div @class(['com-dash-card', 'has-icon' => $card['icon']]) wire:key="card-{{ $card['key'] }}">
                    @if ($card['icon'])
                        <span class="com-dash-icon"><img src="{{ asset('images/commercial/'.$card['icon']) }}" alt="" width="40" height="40"></span>
                    @endif
                    <div class="com-dash-card-body">
                        <div class="com-dash-card-label">{{ $card['label'] }}</div>
                        <div class="com-dash-card-row">
                            <span @class(['com-dash-card-value', 'com-tone-'.($card['tone'] ?? '') => ! empty($card['tone'])]) title="{{ $full }}">{{ $value }}</span>
                            @if ($change !== null)
                                <span @class(['com-arrow', 'is-good' => $good, 'is-bad' => $change != 0 && ! $good, 'is-flat' => $change == 0])>
                                    <x-ui.icon :name="$change > 0 ? 'arrow-up' : ($change < 0 ? 'arrow-down' : 'minus')" class="icon-sm" />
                                    {{ number_format(abs($change), 1) }}{{ $card['change_unit'] === 'pts' ? ' pts' : '%' }}
                                    <span class="sr-only-text">{{ $change > 0 ? 'up' : ($change < 0 ? 'down' : 'no change') }}</span>
                                </span>
                            @endif
                        </div>
                        <div class="com-kpi-meta">{{ $card['text'] }}</div>
                        @if (! empty($card['comparison']))
                            <div class="com-kpi-meta">{{ $card['comparison'] }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>

        {{-- 2 and 3. Billing and collection by month; billing by customer group. --}}
        <div class="grid gap-4 lg:grid-cols-3 dash-row">
            @php
                $chart = $d['chart'];
                $series = [
                    ['label' => 'Billing', 'data' => $chart['billing'], 'color' => 'series-1', 'fill' => true],
                    ['label' => 'Collection', 'data' => $chart['collection'], 'color' => 'series-2'],
                ];
                if ($chart['has_targets']) {
                    $series[] = ['label' => 'Billing '.$chart['target_label'], 'data' => $chart['billing_target'], 'color' => 'series-1', 'dashed' => true];
                    $series[] = ['label' => 'Collection '.$chart['target_label'], 'data' => $chart['collection_target'], 'color' => 'series-2', 'dashed' => true];
                }
            @endphp
            <x-ui.card title="Billing and collection by month" :description="($d['place'] ?? $d['region_name']).', GH¢. The 12 months up to '.$d['to_label'].($chart['has_targets'] ? ', with each month\'s target' : '').'; a month not uploaded is a gap.'" class="lg:col-span-2" wire:key="dash-trend-{{ $d['from'] }}-{{ $d['to'] }}-{{ $segment }}-{{ $d['district_id'] }}">
                <x-ui.chart type="line" :label="'Billing and collection by month, '.($d['place'] ?? $d['region_name'])" unit="GHS"
                    :labels="$chart['labels']" :series="$series" :gaps="true" :notes="$chart['notes']" :height="280" empty-text="No months uploaded yet." />
            </x-ui.card>

            <x-ui.card title="Billing by customer group" :description="($d['place'] ?? $d['region_name']).', '.$d['period_label'].', GH¢'" wire:key="dash-groups-{{ $d['from'] }}-{{ $d['to'] }}-{{ $d['district_id'] }}">
                <x-ui.chart type="doughnut" :label="'Billing by customer group, '.$d['period_label']" unit="GHS" :legend="false" :center="true" :center-text="$fmt::compact('billing', $d['groups']['billing'])" center-caption="GH¢ billed"
                    :labels="array_column($d['groups']['rows'], 'label')" :series="[['label' => 'Billing', 'data' => array_map(fn ($row) => \App\Services\Commercial\Money::cell($row['billing']), $d['groups']['rows'])]]" :height="200" />
                <ul class="com-dash-legend" aria-label="Billing and collection by customer group">
                    @foreach ($d['groups']['rows'] as $i => $row)
                        <li>
                            <span class="com-dash-swatch" style="background: var(--color-series-{{ $i + 1 }})" aria-hidden="true"></span>
                            <span class="com-dash-legend-label">{{ $row['label'] }}</span>
                            <span class="com-dash-legend-value" title="{{ $fmt::kpi('billing', $row['billing']) }}">{{ $fmt::compact('billing', $row['billing']) }}</span>
                            <span class="com-dash-legend-note">{{ $fmt::ratio($row['collection_ratio'], 0) }} collected</span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        </div>

        {{-- 4 and 5. Arrears by days since last payment (needs commercial.view_customers); efficiency by district (region readers). --}}
        @if (isset($d['arrears_ages']) || isset($d['district_efficiency']))
            <div @class(['grid gap-4 dash-row', 'lg:grid-cols-2' => isset($d['arrears_ages']) && isset($d['district_efficiency'])])>
                @isset($d['arrears_ages'])
                    <x-ui.card title="Total Arrears by days since last payment" :description="$d['arrears_ages']['caption']" wire:key="dash-ages-{{ $d['to'] }}-{{ $segment }}-{{ $d['district_id'] }}">
                        <x-ui.chart type="hbar" :label="'Total Arrears by days since last payment, '.$d['to_label']" unit="GHS"
                            :labels="array_column($d['arrears_ages']['rows'], 'label')"
                            :series="[['label' => 'Total Arrears', 'data' => array_map(fn ($row) => \App\Services\Commercial\Money::cell($row['owed']), $d['arrears_ages']['rows'])]]"
                            :value-labels="array_column($d['arrears_ages']['rows'], 'value_label')" :height="240" />
                    </x-ui.card>
                @endisset
                @isset($d['district_efficiency'])
                    @php $eff = $d['district_efficiency']; @endphp
                    <x-ui.card title="Collection efficiency by district" :description="'Every district of the region, '.$d['period_label'].'. Actual ÷ target for the period; the line is 100%.'" wire:key="dash-eff-{{ $d['from'] }}-{{ $d['to'] }}-{{ $segment }}-{{ $d['district_id'] }}">
                        <x-ui.chart type="hbar" :label="'Collection efficiency by district, '.$d['period_label']" unit="%" :min="0" :max="$eff['axis_max']" :reference="['value' => 100, 'label' => '100%']"
                            :labels="array_map(fn ($row) => $row['name'].($row['is_selected'] ? ' (selected)' : ''), $eff['rows'])"
                            :series="[['label' => 'Collection efficiency', 'data' => array_column($eff['rows'], 'efficiency'), 'color' => 'series-2']]" :gaps="true"
                            :value-labels="array_column($eff['rows'], 'value_label')" :height="max(160, 40 * count($eff['rows']) + 40)" />
                        @if (collect($eff['rows'])->contains(fn ($row) => $row['efficiency'] === null))
                            <p class="cell-muted mt-2">A district without a target for the period has no efficiency (shown as "-").</p>
                        @endif
                    </x-ui.card>
                @endisset
            </div>
        @endif

        {{-- 6. Collection ratio by month (heat table). --}}
        @php $heat = $d['heat']; @endphp
        <x-ui.card :title="'Collection ratio by month'" :description="'Collection ÷ billing, the '.count($heat['months']).' months up to '.$d['to_label'].($heat['by'] === 'routes' ? ', by route' : ', by district').'. An empty cell is a month not uploaded.'" :padded="false" class="dash-row">
            <x-ui.table :label="'Collection ratio by month and '.($heat['by'] === 'routes' ? 'route' : 'district')" :sticky="false" dense pin-first>
                <x-slot:head>
                    <tr>
                        <th scope="col">{{ $heat['by'] === 'routes' ? 'Route' : 'District' }}</th>
                        @foreach ($heat['labels'] as $label)
                            <th scope="col" class="num">{{ $label }}</th>
                        @endforeach
                    </tr>
                </x-slot:head>
                @foreach (array_merge($heat['rows'], [$heat['total'] + ['key' => 'total', 'is_total' => true]]) as $row)
                    <tr wire:key="heat-{{ $row['key'] }}" @class(['com-block-total' => $row['is_total'] ?? false])>
                        <th scope="row">{{ $row['name'] }}</th>
                        @foreach ($row['cells'] as $cell)
                            @if (! $cell['uploaded'])
                                <td class="num com-heat com-heat-empty"><span class="sr-only-text">Not uploaded</span></td>
                            @else
                                <td class="num com-heat {{ $bandClass($cell['band']) }}">{{ $fmt::ratio($cell['ratio'], 0) }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="p-4">
                <ul class="com-heat-legend" aria-label="Colour bands">
                    @foreach ($heat['bands'] as $key => $band)
                        <li><span class="com-heat com-heat-{{ $key }} com-heat-chip" aria-hidden="true"></span>{{ $band['label'] }}</li>
                    @endforeach
                    <li><span class="com-heat com-heat-empty com-heat-chip" aria-hidden="true"></span>Not uploaded</li>
                </ul>
            </div>
        </x-ui.card>

        {{-- 7 and 8. Summary table; where districts stand (RankingService::rankingPeers() only). --}}
        @php $summary = $d['summary']; $ranking = $d['ranking']; @endphp
        <div @class(['grid gap-4 dash-row', 'lg:grid-cols-3' => $ranking])>
            <x-ui.card :title="$summary['by'] === 'routes' ? 'Route summary' : 'District summary'" :description="$d['period_label'].'. '.($summary['has_efficiency'] ? 'Efficiency counts '.($segment === 'all' ? 'Private and Government only' : $d['segment_label']).'. ' : '').'Customers and Total Arrears are as at the end of '.$d['to_label'].'.'" :padded="false" @class(['lg:col-span-2' => $ranking])>
                <x-ui.table :label="($summary['by'] === 'routes' ? 'Route' : 'District').' summary, '.$d['period_label']" :sticky="false" dense pin-first>
                    <x-slot:head>
                        <tr>
                            <th scope="col">{{ $summary['by'] === 'routes' ? 'Route' : 'District' }}</th>
                            <th scope="col" class="num">Customers</th>
                            <th scope="col" class="num">Sales (m3)</th>
                            <th scope="col" class="num">Billing (GH¢)</th>
                            <th scope="col" class="num">Collection (GH¢)</th>
                            @if ($summary['has_efficiency'])
                                <th scope="col" class="num">Collection efficiency</th>
                            @else
                                <th scope="col" class="num" title="Collection ÷ billing">Collection ratio</th>
                            @endif
                            <th scope="col" class="num">Total Arrears (GH¢) @include('livewire.commercial.partials.info-tip', ['text' => \App\Services\Commercial\Vocabulary::TOTAL_ARREARS_INFO])</th>
                        </tr>
                    </x-slot:head>
                    @foreach (array_merge($summary['rows'], [$summary['total'] + ['is_total' => true]]) as $row)
                        <tr wire:key="sum-{{ ($row['is_total'] ?? false) ? 'total' : $row['key'] }}" @class(['com-report-total' => $row['is_total'] ?? false])>
                            <th scope="row">
                                @if ($summary['by'] === 'districts' && ! ($row['is_total'] ?? false))
                                    <a class="link" href="{{ route('commercial.district', ['district' => $row['district_id'], 'month' => $d['to'], 'segment' => $segment]) }}">{{ $row['name'] }}</a>
                                @else
                                    {{ $row['name'] }}
                                @endif
                            </th>
                            <td class="num">{{ $fmt::count($row['customers']) }}</td>
                            <td class="num">{{ $fmt::cell('sales', $row['sales']) }}</td>
                            <td class="num">{{ $fmt::cell('billing', $row['billing']) }}</td>
                            <td class="num">{{ $fmt::cell('collection', $row['collection']) }}</td>
                            @if ($summary['has_efficiency'])
                                <td class="num"><span class="com-tone-{{ $row['tone'] ?? 'none' }}">{{ $fmt::percent($row['efficiency']) }}</span></td>
                            @else
                                <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                            @endif
                            <td class="num">{{ $fmt::cell('billing', $row['arrears']) }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            </x-ui.card>

            @if ($ranking)
                @php
                    $podium = collect($ranking['rows'])->filter(fn ($row) => $row['rank'] !== null && $row['rank'] <= 3)->take(3)->values();
                    $ordered = collect([$podium->get(1), $podium->get(0), $podium->get(2)])->filter();
                    $rest = collect($ranking['rows'])->reject(fn ($row) => $podium->contains($row));
                @endphp
                <x-ui.card title="Where districts stand" :description="'Collection efficiency for '.$d['period_label'].', highest first ('.\App\Services\Commercial\RankingService::GROUPS[$ranking['group']].').'">
                    @if ($ranking['sentence'])
                        <p class="dash-row"><strong>{{ $ranking['sentence'] }}</strong></p>
                    @endif
                    @if ($podium->isNotEmpty())
                        <div class="com-podium dash-row" aria-label="Top three on collection efficiency">
                            @foreach ($ordered as $row)
                                <div @class(['com-podium-step', 'place-'.$row['rank'], 'is-you' => $row['is_you']])>
                                    <div class="com-podium-rank">{{ $row['rank'] }}</div>
                                    <div><strong>{{ $row['name'] }}</strong></div>
                                    <div>{{ $fmt::percent($row['efficiency']) }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if ($rest->isNotEmpty())
                        <ol class="com-list" aria-label="The other districts">
                            @foreach ($rest as $row)
                                <li @class(['com-you' => $row['is_you']])>
                                    <span class="com-dash-rank">{{ $row['rank'] ?? '-' }}</span>
                                    <span class="flex-1">@if ($row['is_you'])<strong>{{ $row['name'] }}</strong> <x-ui.badge tone="primary">You</x-ui.badge>@else{{ $row['name'] }}@endif</span>
                                    <span class="cell-muted">{{ $fmt::compact('collection', $row['actual']) }}</span>
                                    <strong>{{ $row['efficiency'] === null ? 'No target' : $fmt::percent($row['efficiency']) }}</strong>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </x-ui.card>
            @endif
        </div>

        <div class="cell-muted">
            @foreach ($d['notes'] as $note)
                <p>{{ $note }}</p>
            @endforeach
        </div>
    @endif
@endif
