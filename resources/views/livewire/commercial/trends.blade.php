@php
    $fmt = \App\Services\Commercial\Format::class;
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $label = fn ($key) => $key ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) : '';
    $direction = ['up' => 'Going up', 'down' => 'Going down', 'steady' => 'Steady'];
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
                            <th scope="col" class="num">On last month</th>
                            <th scope="col" class="num">Same month last year</th>
                            <th scope="col" class="num">Year to date</th>
                            <th scope="col" class="num">3-month average before</th>
                            <th scope="col">Direction</th>
                            @if ($withTargets)
                                <th scope="col" class="num">Year-to-date efficiency</th>
                                <th scope="col" class="num">Of the year's target</th>
                            @endif
                        </tr>
                    </x-slot:head>
                    @foreach (\App\Services\Commercial\CommercialKpiService::KPIS as $key => $kpiLabel)
                        @php $h = $trends['headline'][$key]; @endphp
                        <tr>
                            <th scope="row">{{ $kpiLabel }}</th>
                            <td class="num">{{ $fmt::kpi($key, $h['now'], true) }}</td>
                            <td class="num">{{ $h['change'] === null ? '-' : ($h['change'] > 0 ? '+' : '').$fmt::percent($h['change']) }}</td>
                            <td class="num">{{ $h['last_year'] === null ? 'Not uploaded yet' : (($h['change_last_year'] > 0 ? '+' : '').$fmt::percent($h['change_last_year'])) }}</td>
                            <td class="num">{{ $fmt::kpi($key, $h['ytd'], true) }} <span class="cell-muted">({{ $h['ytd_months'] }} {{ \Illuminate\Support\Str::plural('month', $h['ytd_months']) }})</span></td>
                            <td class="num">{{ $h['average_3m'] === null ? 'Needs 3 earlier months' : $fmt::kpi($key, $h['average_3m'], true) }}</td>
                            <td>{{ $h['direction'] === null ? '-' : $direction[$h['direction']] }}</td>
                            @if ($withTargets)
                                @php $t = $ytdTargets['kpis'][$key]; @endphp
                                <td class="num"><span class="com-tone-{{ $t['ytd_efficiency'] === null ? 'none' : (app(\App\Services\Commercial\CommercialKpiService::class)->tone($t['ytd_efficiency']) ?? 'none') }}">{{ $fmt::percent($t['ytd_efficiency']) }}</span></td>
                                <td class="num">{{ $fmt::percent($t['year_share']) }}</td>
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
                <x-ui.card title="Unbilled and estimated bills (% of customers)">
                    <x-ui.chart type="line" label="Unbilled and estimated shares by month" unit="%" :labels="$labels"
                        :series="[['label' => 'Unbilled', 'data' => $points->pluck('unbilled_share')->map(fn ($v) => $v ?? 0)->all()], ['label' => 'Estimated', 'data' => $points->pluck('estimated_share')->map(fn ($v) => $v ?? 0)->all()]]" :height="240" />
                </x-ui.card>
                <x-ui.card title="Owed and credits (GH¢)">
                    <x-ui.chart type="bar" label="Owed balance and credits by month" unit="GH¢" :labels="$labels"
                        :series="[['label' => 'Owed', 'data' => $points->map(fn ($p) => round($p['owed'] / 100, 2))->all(), 'color' => 'danger'], ['label' => 'Credits', 'data' => $points->map(fn ($p) => round($p['credit'] / 100, 2))->all(), 'color' => 'success']]" :height="240" />
                </x-ui.card>
            </div>

            @php $c = $trends['current']; @endphp
            <div class="ui-stat-grid dash-row">
                <x-ui.stat-tile label="Not billed this month" :value="$fmt::percent($c['unbilled_share'])" icon="file-text" meta="Share of customers" />
                <x-ui.stat-tile label="Estimated bills" :value="$fmt::percent($c['estimated_share'])" icon="triangle-alert" meta="Share of customers" />
                <x-ui.stat-tile label="Estimated because the meter is faulty or missing" :value="$fmt::percent($c['estimated_faulty_share'])" icon="gauge" meta="Share of the estimated bills" />
                <x-ui.stat-tile label="Owed (GH¢)" :value="$money($c['owed'])" icon="wallet" tone="danger" :meta="'Credits GH¢ '.$money($c['credit']).', kept apart'" />
            </div>

            <div class="grid gap-4 lg:grid-cols-2 dash-row">
                <x-ui.card title="Meter health" :padded="false">
                    <x-ui.table :label="'Meter health, '.$label($trends['month'])" :sticky="false">
                        <x-slot:head>
                            <tr><th scope="col">Meter</th><th scope="col" class="num">Customers</th><th scope="col" class="num">Share</th><th scope="col" class="num">Estimated</th><th scope="col" class="num">Billing (GH¢)</th><th scope="col" class="num">Collection (GH¢)</th><th scope="col" class="num">Collection ratio</th></tr>
                        </x-slot:head>
                        @foreach ($trends['meters'] as $m)
                            <tr>
                                <th scope="row">{{ $m['label'] }}</th>
                                <td class="num">{{ number_format($m['accounts']) }}</td>
                                <td class="num">{{ $fmt::percent($m['share']) }}</td>
                                <td class="num">{{ number_format($m['estimated']) }}</td>
                                <td class="num">{{ $money($m['billing']) }}</td>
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
            <p class="cell-muted">Direction compares this month with the average of the three uploaded months before it: within 2% is steady.</p>
        @endif
    @endif
</div>
