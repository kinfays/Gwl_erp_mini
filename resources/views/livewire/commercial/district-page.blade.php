@php
    $fmt = \App\Services\Commercial\Format::class;
    $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
    $targets = $payload['has_targets'] ?? false;
    $sortHeader = function (string $column, string $label) use ($sort, $dir) {
        $active = $sort === $column;
        $arrow = $active ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';

        return '<button type="button" class="btn btn-ghost btn-sm" wire:click="sortBy(\''.$column.'\')" aria-label="Sort by '.e($label).'">'.e($label).$arrow.'</button>';
    };
@endphp
<div>
    @assets
        @vite('resources/js/charts.js')
    @endassets

    <x-ui.page-header :title="$district->district_name" :description="'Sales, billing and collection of the district'.($monthLabel ? ' for '.$monthLabel : '').', and its routes.'">
        @if ($payload && $canExport)
            <x-slot:actions>
                <x-ui.button :href="route('commercial.export', ['report' => 'district', 'format' => 'xlsx', 'district' => $district->id, 'month' => $context['month'], 'segment' => $segment])" file="xlsx">Excel</x-ui.button>
                <x-ui.button :href="route('commercial.export', ['report' => 'district', 'format' => 'pdf', 'district' => $district->id, 'month' => $context['month'], 'segment' => $segment])" file="pdf">PDF</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @include('livewire.commercial.partials.reach-notice')

    @if ($siblings->count() > 1)
        <x-ui.card class="dash-row">
            <x-ui.select label="District" wire:model.live="switchTo">
                @foreach ($siblings as $sibling)
                    <option value="{{ $sibling->id }}">{{ $sibling->district_name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.card>
    @endif

    @include('livewire.commercial.partials.toolbar', ['picksRegion' => false])
    @include('livewire.commercial.partials.partial-collection', ['partialCollection' => $payload['collection_partial'] ?? false])

    @if (! $payload || ! $row)
        <x-ui.empty-state icon="upload" title="No month has been uploaded yet." />
    @elseif (! $row['has_figures'])
        <x-ui.empty-state icon="map-pin" :title="$district->district_name.' has no figures for '.$monthLabel.'.'" description="The district did not appear in the billing report of this month." />
    @else
        @include('livewire.commercial.partials.targets-notice', ['payload' => $payload])
        <section class="com-kpis dash-row" aria-label="The three headline figures of the district">
            @foreach (['sales', 'billing', 'collection'] as $key)
                @include('livewire.commercial.partials.kpi-card', [
                    'kpi' => $key,
                    'values' => $row['kpis'][$key],
                    'hasTargets' => $targets,
                    'segment' => $payload['segment'],
                    'note' => $key === 'collection' ? $kpi->collectionRatioSentence($row['collection_ratio']) : null,
                ])
            @endforeach
        </section>

        <x-ui.card :title="'Year to date ('.$payload['ytd_months'].' '.\Illuminate\Support\Str::plural('month', $payload['ytd_months']).' uploaded in '.substr($context['month'], 0, 4).')'" :padded="false" class="dash-row">
            <x-ui.table label="Year to date" :sticky="false">
                <x-slot:head>
                    <tr>
                        <th scope="col">Figure</th>
                        <th scope="col" class="num">So far this year</th>
                        @if ($targets)
                            <th scope="col" class="num">Target so far</th>
                            <th scope="col" class="num">Efficiency so far</th>
                            <th scope="col" class="num">Year's target</th>
                            <th scope="col" class="num">Of the year's target</th>
                        @endif
                    </tr>
                </x-slot:head>
                @foreach (\App\Services\Commercial\CommercialKpiService::KPIS as $key => $label)
                    @php $values = $row['kpis'][$key]; @endphp
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td class="num">{{ $fmt::kpi($key, $values['ytd_actual']) }}</td>
                        @if ($targets)
                            <td class="num">{{ $values['ytd_target'] === null ? 'No target' : $fmt::kpi($key, $values['ytd_target']) }}</td>
                            <td class="num"><span class="com-tone-{{ $kpi->tone($values['ytd_efficiency']) ?? 'none' }}">{{ $fmt::percent($values['ytd_efficiency']) }}</span></td>
                            <td class="num">{{ $values['year_target'] === null ? 'No target' : $fmt::kpi($key, $values['year_target']) }}</td>
                            <td class="num">{{ $fmt::percent($values['year_share']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </x-ui.table>
            @if ($targets)
                <div class="p-4"><p class="cell-muted">The target so far is the monthly target x the months uploaded this year (a month never uploaded does not count). The year's target is the monthly target x 12.</p></div>
            @endif
        </x-ui.card>

        <div class="grid gap-4 lg:grid-cols-3 dash-row">
            @foreach (\App\Services\Commercial\CommercialKpiService::KPIS as $key => $label)
                @php
                    $points = collect($payload['series']);
                    $toNumber = fn ($value) => $value === null ? null : ($key === 'sales' ? (float) \App\Services\Commercial\Volume::normalise($value) : round(((int) $value) / 100, 2));
                    // Against the target, the All view shows Private + Government (what its Total target is measured on).
                    $actualKey = $payload['segment'] === 'all' && $targets ? $key.'_measured' : $key;
                    $series = [['label' => $payload['segment'] === 'all' && $targets ? 'Actual (Private + Government)' : 'Actual', 'data' => $points->map(fn ($p) => $toNumber($p[$actualKey]))->all()]];
                    if ($targets && $points->contains(fn ($p) => $p[$key.'_target'] !== null)) {
                        // The target is the same every month of the year: a flat line.
                        $series[] = ['label' => 'Monthly target', 'data' => $points->map(fn ($p) => $toNumber($p[$key.'_target']))->all(), 'color' => 'series-4', 'line' => true];
                    }
                @endphp
                <x-ui.card :title="$label.' month by month'" wire:key="chart-{{ $key }}-{{ $context['month'] }}-{{ $segment }}">
                    <x-ui.chart type="bar" :label="$label.' of '.$district->district_name.' month by month, '.substr($context['month'], 0, 4)" :unit="\App\Services\Commercial\CommercialKpiService::UNITS[$key]"
                        :labels="$points->map(fn ($p) => \App\Services\Commercial\Period::fromKey($p['month'])->format('M'))->all()" :series="$series" :height="220" empty-text="No months uploaded yet." />
                </x-ui.card>
            @endforeach
        </div>

        @if (! empty($payload['attention']))
            <x-ui.card title="Routes needing attention" class="dash-row">
                <ul class="com-list">
                    @foreach ($payload['attention'] as $item)
                        <li>
                            <x-ui.icon :name="$item['kind'] === 'far_above' ? 'info' : 'triangle-alert'" class="icon-sm" />
                            <span><strong>{{ $district->district_name }} {{ $item['route_code'] }}</strong>: {{ $item['reason'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif

        <x-ui.card :title="'Routes ('.count($payload['routes']).')'" :padded="false" class="dash-row">
            <div class="p-4 com-toolbar">
                <x-ui.input label="Find a route" wire:model.live.debounce.300ms="search" placeholder="Route code, e.g. 4601" icon="search" inputmode="numeric" />
                <x-ui.segmented label="Which routes" wire:model.live="show" :options="['all' => 'All routes', 'attention' => 'Needing attention']" />
            </div>
            <x-ui.table :label="'Routes of '.$district->district_name.', '.$monthLabel" pin-first>
                <x-slot:head>
                    <tr>
                        <th scope="col">{!! $sortHeader('route_code', 'Route') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('accounts', 'Customers') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('sales', 'Sales (m3)') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('billing', 'Billing (GH¢)') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('collection', 'Collection (GH¢)') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('collection_ratio', 'Collection ratio') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('share', 'Share of billing') !!}</th>
                        <th scope="col" class="num">{!! $sortHeader('owed', 'Total Arrears (GH¢)') !!} @include('livewire.commercial.partials.info-tip', ['text' => \App\Services\Commercial\Vocabulary::TOTAL_ARREARS_INFO])</th>
                    </tr>
                </x-slot:head>
                @forelse ($routes as $route)
                    <tr wire:key="route-{{ $route['route_code'] }}">
                        <th scope="row">{{ $district->district_name }} {{ $route['route_code'] }} @if ($route['needs_attention']) <x-ui.badge tone="warning">look</x-ui.badge> @endif</th>
                        <td class="num">{{ number_format($route['figures']['accounts']) }}</td>
                        <td class="num">{{ $fmt::cell('sales', $route['figures']['sales']) }}</td>
                        <td class="num">{{ $fmt::cell('billing', $route['figures']['billing']) }}</td>
                        <td class="num">{{ $fmt::cell('collection', $route['figures']['collection']) }}</td>
                        <td class="num">{{ $fmt::ratio($route['collection_ratio']) }}</td>
                        <td class="num">{{ $fmt::percent($route['share']) }}</td>
                        <td class="num">{{ $fmt::cell('billing', $route['figures']['owed']) }}</td>
                    </tr>
                @empty
                    <x-ui.empty-row :colspan="8" icon="search" title="No route matches." />
                @endforelse
            </x-ui.table>
            <div class="p-4"><p class="cell-muted">Routes have no targets, so no efficiency. "Total Arrears" adds up the balances above zero only; customers in credit are not netted off.</p></div>
        </x-ui.card>
    @endif

    {{-- Every group of the district, whichever group is on screen (it is the company report's layout). --}}
    @if (! empty($payload['breakdown']) && $payload['breakdown']['total']['accounts'] > 0)
        @include('livewire.commercial.partials.category-breakdown', ['breakdown' => $payload['breakdown'], 'scopeLabel' => $district->district_name.', '.$monthLabel])
    @endif
</div>
