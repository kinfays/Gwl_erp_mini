@php
    $fmt = \App\Services\Commercial\Format::class;
    $monthLabel = ($report['month'] ?? null) ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($report['month'])) : null;
@endphp
<div>
    @assets
        @vite('resources/js/charts.js')
    @endassets

    <x-ui.page-header title="Non-revenue water (NRW)" :description="'Water supplied (Distribution) against water billed to all customers (Commercial), by district'.($monthLabel ? ', '.$monthLabel : '').'. Indicative.'">
        @if ($enabled && $canExport && ($report['month'] ?? null))
            <x-slot:actions>
                <x-ui.button :href="route('commercial.export.nrw', ['format' => 'xlsx', 'month' => $report['month'], 'region' => $picksRegion ? $regionId : null])" file="xlsx">Excel</x-ui.button>
                <x-ui.button :href="route('commercial.export.nrw', ['format' => 'pdf', 'month' => $report['month'], 'region' => $picksRegion ? $regionId : null])" file="pdf">PDF</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if (! $enabled)
        <x-ui.alert tone="info" role="status" class="dash-row">
            NRW needs both the Commercial and the Distribution module (the water supplied comes from Distribution). The Distribution module is switched off, so there is nothing to show.
        </x-ui.alert>
    @else
        @include('livewire.commercial.partials.reach-notice')

        @if ($hasReach)
            @include('livewire.commercial.partials.toolbar', ['showSegments' => false])

            @if (empty($report['rows']) || ! $report['month'])
                <x-ui.empty-state icon="droplets" title="Nothing to compare yet." description="NRW needs a month with a billing upload and the supply input volumes entered in Distribution." />
            @else
                @if (! $report['money'])
                    <p class="cell-muted dash-row">You see volumes only. The value of water lost needs access to the Commercial figures.</p>
                @endif

                <x-ui.card :title="'Districts, '.$monthLabel" class="dash-row">
                    @include('livewire.partials.nrw-table', [
                        'report' => $report,
                        'linkDistrict' => $linksDistricts ? fn (int $id) => route('commercial.district', ['district' => $id, 'month' => $report['month']]) : null,
                    ])
                </x-ui.card>

                @include('livewire.partials.nrw-trend', ['report' => $report, 'trendDistrict' => $district ? (int) $district : null, 'rolling' => (bool) $rolling])

                @if ($ranking)
                    <x-ui.card title="Where the districts stand on NRW" class="dash-row">
                        @if ($ranking['sentence'])
                            <p class="dash-row"><strong>{{ $ranking['sentence'] }}</strong></p>
                        @endif
                        @if (empty($ranking['rows']))
                            <p class="cell-muted">No district has both the supply and the billing in for {{ $monthLabel }}, so there is no ranking.</p>
                        @else
                            <x-ui.table label="Districts ranked on NRW %, lowest first" :sticky="false" dense>
                                <x-slot:head>
                                    <tr>
                                        <th scope="col" class="num">Rank</th>
                                        <th scope="col">District</th>
                                        <th scope="col" class="num">NRW %</th>
                                    </tr>
                                </x-slot:head>
                                @foreach ($ranking['rows'] as $row)
                                    <tr @class(['com-you' => $row['is_you']])>
                                        <td class="num">{{ $row['rank'] }}</td>
                                        <th scope="row">{{ $row['name'] }} @if ($row['is_you']) <x-ui.badge tone="primary">You</x-ui.badge> @endif</th>
                                        <td class="num">{{ $fmt::percent($row['nrw_pct']) }}</td>
                                    </tr>
                                @endforeach
                            </x-ui.table>
                        @endif
                        <p class="cell-muted mt-2">Lowest NRW % is best. Only districts whose month is OK are ranked; Head Office and the regional office are never in it. Ties share a rank. Indicative.</p>
                    </x-ui.card>
                @endif
            @endif
        @endif
    @endif
</div>
