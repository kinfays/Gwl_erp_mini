@php
    $fmt = \App\Services\Commercial\Format::class;
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $label = fn ($key) => $key ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) : '';
    $arrow = fn (?string $value) => view('livewire.commercial.partials.trend-arrow', ['arrow' => $value])->render();
@endphp
<div>
    @assets
        @vite('resources/js/charts.js')
    @endassets

    <x-ui.page-header title="Trends and insights" :description="'How the figures move from month to month'.($context['month'] ? ', up to '.$label($context['month']) : '').'.'" />

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar')

        @if ($districtChoices->count() > 1)
            <x-ui.card class="dash-row">
                <x-ui.select label="District" wire:model.live="district">
                    <option value="">Every district</option>
                    @foreach ($districtChoices as $choice)
                        <option value="{{ $choice->id }}">{{ $choice->district_name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.card>
        @endif

        @if (! $trends || ($trends['months'] ?? 0) === 0)
            <x-ui.empty-state icon="trending-up" title="No month has been uploaded yet." />
        @else
            @if (! $trends['enough'])
                <x-ui.alert tone="info" role="status" class="dash-row">Upload more months to see trends: they need at least {{ $minMonths }} uploaded months ({{ $trends['months'] }} so far). The figures of the months uploaded are below.</x-ui.alert>
            @endif

            @php
                $ytdTargets = $trends['targets'] ?? null;
                $withTargets = $ytdTargets && $ytdTargets['has_targets'];
            @endphp
            @if ($ytdTargets)
                @include('livewire.commercial.partials.targets-notice', ['payload' => $ytdTargets])
            @endif
            <x-ui.card :title="'Headline figures, '.$label($trends['month'])" :padded="false" class="dash-row">
                <x-ui.table label="Headline trends" :sticky="false">
                    <x-slot:head>
                        <tr>
                            <th scope="col">Figure</th>
                            <th scope="col" class="num">This month</th>
                            <th scope="col" class="num">Efficiency</th>
                            <th scope="col" class="num">Against last month</th>
                            <th scope="col" class="num">Against same month last year</th>
                            <th scope="col" class="num">Year to date</th>
                            <th scope="col" class="num">3-month average before</th>
                            @if ($withTargets)
                                <th scope="col" class="num">Year-to-date efficiency</th>
                            @endif
                        </tr>
                    </x-slot:head>
                    @foreach (\App\Services\Commercial\CommercialKpiService::KPIS as $key => $kpiLabel)
                        @php $h = $trends['headline'][$key]; @endphp
                        <tr>
                            <th scope="row">{{ $kpiLabel }}</th>
                            <td class="num">{{ $fmt::kpi($key, $h['now'], true) }} {!! $arrow($h['now_arrow']) !!}</td>
                            <td class="num">
                                @if (! $h['has_target_view'] || $h['efficiency'] === null)
                                    -
                                @else
                                    <span class="com-tone-{{ $h['efficiency_tone'] ?? 'none' }}">{{ $fmt::percent($h['efficiency']) }}</span> {!! $arrow($h['efficiency_arrow']) !!}
                                @endif
                            </td>
                            <td class="num">{{ $h['change'] === null ? '-' : ($h['change'] > 0 ? '+' : '').$fmt::percent($h['change']) }} {!! $arrow($h['change_arrow']) !!}</td>
                            <td class="num">{{ $h['last_year'] === null ? 'Not uploaded yet' : (($h['change_last_year'] > 0 ? '+' : '').$fmt::percent($h['change_last_year'])) }} {!! $arrow($h['last_year_arrow']) !!}</td>
                            <td class="num">{{ $fmt::kpi($key, $h['ytd'], true) }} <span class="cell-muted">({{ $h['ytd_months'] }} {{ \Illuminate\Support\Str::plural('month', $h['ytd_months']) }})</span></td>
                            <td class="num">{{ $h['average_3m'] === null ? 'Needs 3 earlier months' : $fmt::kpi($key, $h['average_3m'], true) }} {!! $h['average_3m'] === null ? '' : $arrow($h['average_arrow']) !!}</td>
                            @if ($withTargets)
                                @php $t = $ytdTargets['kpis'][$key]; @endphp
                                <td class="num"><span class="com-tone-{{ $t['ytd_efficiency'] === null ? 'none' : (app(\App\Services\Commercial\CommercialKpiService::class)->tone($t['ytd_efficiency']) ?? 'none') }}">{{ $fmt::percent($t['ytd_efficiency']) }}</span></td>
                            @endif
                        </tr>
                    @endforeach
                </x-ui.table>
            </x-ui.card>

            @php
                $points = collect($trends['series']);
                $labels = $points->map(fn ($p) => \App\Services\Commercial\Period::fromKey($p['month'])->format('M y'))->all();
            @endphp
            <div class="grid gap-4 lg:grid-cols-2 dash-row" wire:key="trend-charts-{{ $trends['month'] }}-{{ $segment }}-{{ $district }}">
                <x-ui.card title="Billing and collection (GH¢)">
                    <x-ui.chart type="line" label="Billing and collection by month" unit="GH¢" :labels="$labels"
                        :series="[['label' => 'Billing', 'data' => $points->map(fn ($p) => round($p['billing'] / 100, 2))->all()], ['label' => 'Collection', 'data' => $points->map(fn ($p) => round($p['collection'] / 100, 2))->all()]]" :height="240" />
                </x-ui.card>
                <x-ui.card title="Collection ratio (%)">
                    <x-ui.chart type="line" label="Collection ratio by month" :labels="$labels"
                        :series="[['label' => 'Collection ratio %', 'data' => $points->map(fn ($p) => $p['collection_ratio'] === null ? 0 : round($p['collection_ratio'] * 100, 1))->all()]]" :height="240" />
                </x-ui.card>
                <x-ui.card title="Not billed and billed on an estimate (% of customers)">
                    <x-ui.chart type="line" label="Not billed and billed on an estimate, shares by month" unit="%" :labels="$labels"
                        :series="[['label' => 'Not billed', 'data' => $points->pluck('unbilled_share')->map(fn ($v) => $v ?? 0)->all()], ['label' => \App\Services\Commercial\Vocabulary::ESTIMATED_LABEL, 'data' => $points->pluck('estimated_share')->map(fn ($v) => $v ?? 0)->all()]]" :height="240" />
                </x-ui.card>
                <x-ui.card title="Total Arrears and credits (GH¢)">
                    <x-ui.chart type="bar" label="Total Arrears and credits by month" unit="GH¢" :labels="$labels"
                        :series="[['label' => 'Total Arrears', 'data' => $points->map(fn ($p) => round($p['owed'] / 100, 2))->all(), 'color' => 'danger'], ['label' => 'Credits', 'data' => $points->map(fn ($p) => round($p['credit'] / 100, 2))->all(), 'color' => 'success']]" :height="240" />
                </x-ui.card>
            </div>

            @php $c = $trends['current']; @endphp
            @if ($trends['quality'])
                @php $q = $trends['quality']; @endphp
                <div class="grid gap-4 lg:grid-cols-3 dash-row">
                    <x-ui.card title="Billing quality" :description="'How the bills of '.$label($trends['month']).' were made. Billed this month is the Month Total of those accounts; the % of value is its share of the group\'s billing this month.'" :padded="false" class="lg:col-span-2">
                        <x-ui.table :label="'Billing quality, '.$label($trends['month'])" :sticky="false">
                            <x-slot:head>
                                <tr><th scope="col">Bills</th><th scope="col" class="num">Customers</th><th scope="col" class="num">Share of customers</th><th scope="col" class="num">Billed this month (GH¢)</th><th scope="col" class="num">% of value</th></tr>
                            </x-slot:head>
                            @foreach ($q['rows'] as $row)
                                <tr wire:key="quality-{{ $row['key'] }}" @class(['font-semibold' => $row['key'] === 'estimated'])>
                                    <th scope="row">
                                        {{ $row['label'] }}
                                        @if ($row['info'])
                                            <span class="com-info" tabindex="0" role="note" title="{{ $row['info'] }}" aria-label="{{ $row['info'] }}"><x-ui.icon name="info" class="icon-sm" /></span>
                                        @endif
                                    </th>
                                    <td class="num">{{ $row['customers'] === null ? '-' : number_format($row['customers']) }}</td>
                                    <td class="num">{{ $fmt::percent($row['customer_share']) }}</td>
                                    <td class="num">{{ $row['billed'] === null ? '-' : $money($row['billed']) }}</td>
                                    <td class="num">{{ $fmt::percent($row['value_share']) }}</td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                        @unless ($q['split'])
                            <div class="p-4"><p class="cell-muted">This month was uploaded before the two estimates were kept apart, so they cannot be split ("-"). Upload the month again to split them; "{{ \App\Services\Commercial\Vocabulary::ESTIMATED_LABEL }}" (both together) is complete.</p></div>
                        @endunless
                    </x-ui.card>
                    <x-ui.stat-tile label="Total Arrears (GH¢)" :value="$money($c['owed'])" icon="wallet" tone="danger" :meta="'Credits GH¢ '.$money($c['credit']).', kept apart'" />
                </div>
            @endif

            <div class="grid gap-4 lg:grid-cols-2 dash-row">
                <x-ui.card title="Meter health" :padded="false">
                    <x-ui.table :label="'Meter health, '.$label($trends['month'])" :sticky="false">
                        <x-slot:head>
                            <tr><th scope="col">Meter</th><th scope="col" class="num">Customers</th><th scope="col" class="num">Share</th><th scope="col" class="num">Billed on an estimate</th><th scope="col" class="num">Billed this month (GH¢)</th><th scope="col" class="num">% of value</th><th scope="col" class="num">Collection (GH¢)</th><th scope="col" class="num">Collection ratio</th></tr>
                        </x-slot:head>
                        @foreach ($trends['meters'] as $m)
                            <tr>
                                <th scope="row">{{ $m['label'] }}</th>
                                <td class="num">{{ number_format($m['accounts']) }}</td>
                                <td class="num">{{ $fmt::percent($m['share']) }}</td>
                                <td class="num">{{ number_format($m['estimated']) }}</td>
                                <td class="num">{{ $money($m['billing']) }}</td>
                                <td class="num">{{ $fmt::percent($m['billing_share']) }}</td>
                                <td class="num">{{ $money($m['collection']) }}</td>
                                <td class="num">{{ $fmt::ratio($m['collection_ratio']) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>

                <x-ui.card title="Category mix" :padded="false">
                    <x-ui.table :label="'Billing and collection by service category, '.$label($trends['month'])" :sticky="false">
                        <x-slot:head>
                            <tr><th scope="col">Category</th><th scope="col" class="num">Customers</th><th scope="col" class="num">Share of billing</th><th scope="col" class="num">Share of collection</th></tr>
                        </x-slot:head>
                        @forelse ($trends['categories'] as $cat)
                            <tr>
                                <th scope="row">{{ $cat['category_label'] }} @if ($segment === 'all') <span class="cell-muted">({{ $cat['group'] }})</span>@endif</th>
                                <td class="num">{{ number_format($cat['accounts']) }}</td>
                                <td class="num">{{ $fmt::percent($cat['billing_share']) }}</td>
                                <td class="num">{{ $fmt::percent($cat['collection_share']) }}</td>
                            </tr>
                        @empty
                            <x-ui.empty-row :colspan="4" title="No figures this month." />
                        @endforelse
                    </x-ui.table>
                </x-ui.card>
            </div>
            <p class="cell-muted">Arrows: on This month, against the average of the three uploaded months before it; on the comparisons, the change itself; on the 3-month average, against the average a month earlier; on Efficiency, against last month's efficiency in percentage points. Within 2 (% or points) is steady.</p>
        @endif
    @endif
</div>
