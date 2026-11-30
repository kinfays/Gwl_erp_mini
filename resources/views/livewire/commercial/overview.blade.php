{{-- Two tabs in the URL (?tab=): the Overview below, and the Dashboard (partials/dashboard, DashboardService's payload). --}}
<div>
@if ($tab === 'dashboard')
    @include('livewire.commercial.partials.dashboard')
@else
    @php
        $fmt = \App\Services\Commercial\Format::class;
        $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
    @endphp
    <x-ui.page-header title="Commercial overview" :description="'Sales, billing and collection'.($monthLabel ? ' for '.$monthLabel : '').($context['region_name'] ? ', '.$context['region_name'] : '').'.'">
        <x-slot:actions>
            @include('livewire.commercial.partials.overview-tabs')
            @if ($overview && $canExport)
                <x-ui.button :href="route('commercial.export', ['report' => 'overview', 'format' => 'xlsx', 'month' => $context['month'], 'segment' => $segment, 'region' => $picksRegion ? $regionId : null])" file="xlsx">Excel</x-ui.button>
                <x-ui.button :href="route('commercial.export', ['report' => 'overview', 'format' => 'pdf', 'month' => $context['month'], 'segment' => $segment, 'region' => $picksRegion ? $regionId : null])" file="pdf">PDF</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar')
        @include('livewire.commercial.partials.partial-collection', ['partialCollection' => $overview['collection_partial'] ?? false])

        @if ($unmapped !== [])
            <x-ui.alert tone="info" role="status" class="dash-row" title="Categories not in a group">
                {{ number_format(array_sum(array_column($unmapped, 'accounts'))) }} customers this month are in service categories that are not in the category groups, so they are counted under Others as Unknown:
                {{ implode(', ', array_map(fn ($u) => ($u['code'] === '' ? 'blank' : $u['code']).' ('.number_format($u['accounts']).')', $unmapped)) }}.
                <a class="link" href="{{ route('commercial.categories') }}">Place them in a group</a>.
            </x-ui.alert>
        @endif

        @if (! $overview)
            <x-ui.empty-state icon="upload" title="No month has been uploaded yet." description="The regional office uploads the billing system's Detailed Billing Report every month; the figures appear here once it is published.">
                @if ($mayUpload)
                    <x-ui.button :href="route('commercial.uploads')" variant="primary" icon="upload">Upload a month</x-ui.button>
                @endif
            </x-ui.empty-state>
        @else
            @php $total = $overview['total']; @endphp
            @include('livewire.commercial.partials.targets-notice', ['payload' => $overview])
            <section class="com-kpis dash-row" aria-label="The three headline figures">
                @foreach (['sales', 'billing', 'collection'] as $key)
                    @include('livewire.commercial.partials.kpi-card', [
                        'kpi' => $key,
                        'values' => $total['kpis'][$key],
                        'hasTargets' => $overview['has_targets'],
                        'isTotal' => count($overview['districts']) > 1,
                        'segment' => $overview['segment'],
                        'note' => $key === 'collection' ? $kpi->collectionRatioSentence($total['collection_ratio']) : null,
                    ])
                @endforeach
            </section>

            <div class="grid gap-4 lg:grid-cols-3 dash-row">
                <x-ui.card title="Districts at a glance" :padded="false" class="lg:col-span-2">
                    <x-ui.table :label="'Districts at a glance, '.$monthLabel" :sticky="false">
                        <x-slot:head>
                            <tr>
                                <th scope="col">District</th>
                                <th scope="col" class="num">Sales (m3)</th>
                                <th scope="col" class="num">Billing (GH¢)</th>
                                <th scope="col" class="num">Collection (GH¢)</th>
                                @if ($overview['has_targets'])
                                    <th scope="col" class="num" @if ($overview['efficiency_label']) title="{{ $overview['efficiency_label'] }}" @endif>{{ $overview['efficiency_label'] ? 'Total collection efficiency' : 'Collection efficiency' }}</th>
                                @endif
                                <th scope="col" class="num" title="Collection ÷ billing × 100">Collection ratio</th>
                            </tr>
                        </x-slot:head>
                        @foreach ($overview['districts'] as $row)
                            <tr wire:key="glance-{{ $row['district_id'] }}">
                                <th scope="row"><a class="link" href="{{ route('commercial.district', ['district' => $row['district_id'], 'month' => $context['month'], 'segment' => $segment]) }}">{{ $row['name'] }}</a></th>
                                @if ($row['has_figures'])
                                    <td class="num">{{ $fmt::cell('sales', $row['kpis']['sales']['actual']) }}</td>
                                    <td class="num">{{ $fmt::cell('billing', $row['kpis']['billing']['actual']) }}</td>
                                    <td class="num">{{ $fmt::cell('collection', $row['kpis']['collection']['actual']) }}</td>
                                    @if ($overview['has_targets'])
                                        <td class="num"><span class="com-tone-{{ $row['kpis']['collection']['tone'] ?? 'none' }}">{{ $fmt::percent($row['kpis']['collection']['efficiency']) }}</span></td>
                                    @endif
                                    <td class="num">{{ $fmt::ratio($row['collection_ratio']) }}</td>
                                @else
                                    <td class="cell-muted" colspan="{{ $overview['has_targets'] ? 5 : 4 }}">No figures this month</td>
                                @endif
                            </tr>
                        @endforeach
                    </x-ui.table>
                    <div class="p-4"><a class="link" href="{{ route('commercial.districts', ['month' => $context['month'], 'segment' => $segment]) }}">See every figure by district</a></div>
                </x-ui.card>

                <x-ui.card title="Things to look at">
                    @if ($insights === [])
                        <p class="cell-muted">Nothing stands out this month.</p>
                    @else
                        <ul class="com-list">
                            @foreach ($insights as $item)
                                <li>
                                    <x-ui.icon :name="$item['tone'] === 'danger' ? 'circle-alert' : ($item['tone'] === 'warning' ? 'triangle-alert' : 'info')" class="icon-sm com-tone-{{ $item['tone'] === 'info' ? 'none' : $item['tone'] }}" />
                                    <a class="link" href="{{ route($item['route'], $item['params']) }}">{{ $item['text'] }}</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </div>

            <p class="cell-muted">
                @if ($overview['has_targets'])
                    Efficiency is the actual against the month's target (one monthly value for every month of the year): green from 100%, amber from 85%, red below.
                    @if ($overview['efficiency_label']) On All it is the {{ $overview['efficiency_label'] }}. @endif
                @endif
                Arrows compare with {{ $overview['previous_month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($overview['previous_month'])) : 'the month before, once it is uploaded' }}.
            </p>
        @endif
    @endif
@endif
</div>
