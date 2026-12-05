@php
    $fmt = \App\Services\Commercial\Format::class;
    $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
    $columns = ['private' => 'Private', 'mda' => 'Government', 'all' => 'Total'];
    $units = ['sales' => 'Sales (m3)', 'billing' => 'Billing (GH¢)', 'collection' => 'Collection (GH¢)'];
    $missingText = fn (array $missing) => count($missing) === 2 ? 'No targets' : (in_array('mda', $missing, true) ? 'Government target missing' : 'Private target missing');
@endphp
<div>
    <x-ui.page-header title="Districts" :description="'Every district'.($context['region_name'] ? ' of '.$context['region_name'] : '').($monthLabel ? ' for '.$monthLabel : '').': Private, Government (MDAs) and their Total.'" />

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar', ['showSegments' => false])
        @include('livewire.commercial.partials.partial-collection', ['partialCollection' => $grid['collection_partial'] ?? false])

        @if (! $grid)
            <x-ui.empty-state icon="upload" title="No month has been uploaded yet." />
        @else
            @include('livewire.commercial.partials.targets-notice', ['payload' => $overview])

            <x-ui.card class="dash-row">
                <div class="ui-field">
                    <span class="ui-label" aria-hidden="true">Show</span>
                    <x-ui.segmented label="What the tables show" wire:model.live="show" :options="$views" />
                </div>
            </x-ui.card>

            <div class="grid gap-4 xl:grid-cols-3 dash-row">
                @foreach ($units as $kpi => $heading)
                    <x-ui.card :title="$heading.($show === 'target' ? ', target a month' : ($show === 'efficiency' ? ', efficiency' : ''))" :padded="false" wire:key="grid-{{ $kpi }}-{{ $show }}">
                        <x-ui.table :label="$heading.' by district, '.$monthLabel.' ('.$views[$show].')'" :sticky="false" dense>
                            <x-slot:head>
                                <tr>
                                    <th scope="col">District</th>
                                    @foreach ($columns as $segment => $label)
                                        <th scope="col" class="num" @if ($segment === 'all') title="Private + Government" @endif>{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </x-slot:head>
                            @foreach ($grid['kpis'][$kpi] as $row)
                                <tr wire:key="grid-{{ $kpi }}-{{ $row['is_total'] ? 'total' : $row['district_id'] }}" @class(['font-semibold' => $row['is_total']])>
                                    <th scope="row">
                                        @if ($row['is_total'])
                                            {{ $row['name'] }}
                                        @else
                                            <a class="link" href="{{ route('commercial.district', ['district' => $row['district_id'], 'month' => $context['month']]) }}">{{ $row['name'] }}</a>
                                        @endif
                                    </th>
                                    @foreach ($columns as $segment => $label)
                                        @php $cell = $row['cells'][$segment]; @endphp
                                        <td class="num">
                                            @if ($show === 'actual')
                                                {{ $cell['actual'] === null ? '-' : $fmt::cell($kpi, $cell['actual']) }}
                                            @elseif ($show === 'target')
                                                @if ($cell['target'] !== null)
                                                    {{ $fmt::cell($kpi, $cell['target']) }}
                                                @elseif ($row['is_total'])
                                                    <span class="cell-muted">Not every district has one</span>
                                                @elseif ($segment === 'all' && $cell['missing'] !== [])
                                                    <span class="cell-muted">{{ $missingText($cell['missing']) }}</span>
                                                @else
                                                    <span class="cell-muted">No target</span>
                                                @endif
                                            @else
                                                <span class="com-tone-{{ $cell['tone'] ?? 'none' }}">{{ $fmt::percent($cell['efficiency']) }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </x-ui.table>
                    </x-ui.card>
                @endforeach
            </div>

            <x-ui.card title="Collection ratio" :padded="false" class="dash-row">
                <x-ui.table :label="'Collection ratio by district, '.$monthLabel" :sticky="false" dense>
                    <x-slot:head>
                        <tr>
                            <th scope="col">District</th>
                            @foreach ($columns as $segment => $label)
                                <th scope="col" class="num">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </x-slot:head>
                    @foreach ($grid['collection_ratio'] as $row)
                        <tr wire:key="ratio-{{ $row['is_total'] ? 'total' : $row['district_id'] }}" @class(['font-semibold' => $row['is_total']])>
                            <th scope="row">{{ $row['name'] }}</th>
                            @foreach ($columns as $segment => $label)
                                <td class="num">{{ $fmt::ratio($row[$segment]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </x-ui.table>
            </x-ui.card>

            <p class="cell-muted dash-row">
                Total is always Private + Government (MDAs). The target of a month is the district's one monthly value for the year.
                The region total target is the sum of its districts' and is shown only when every district with figures this year has one.
                The collection ratio is collection ÷ billing × 100: above 100% means more money came in than was billed this month (old debts paid).
            </p>

            @if ($breakdown)
                @include('livewire.commercial.partials.category-breakdown', [
                    'breakdown' => $breakdown,
                    'scopeLabel' => trim(($breakdownDistrict ? $breakdownDistrict->district_name : 'All districts of '.($context['region_name'] ?? 'the region')).', '.$monthLabel, ', '),
                    'districtChoices' => $breakdownChoices,
                    'exportParams' => $canExport ? array_filter(['report' => 'breakdown', 'month' => $context['month'], 'district' => $district, 'region' => $picksRegion ? $regionId : null]) : [],
                ])
            @endif
        @endif
    @endif
</div>
