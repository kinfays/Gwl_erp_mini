@php
    $monthLabel = ($report['month'] ?? null) ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($report['month'])) : null;
@endphp
<div>
    @assets
        @vite('resources/js/charts.js')
    @endassets

    <x-ui.page-header title="Non-revenue water (NRW)" :description="'Water supplied against water billed, in cubic metres, by district'.($monthLabel ? ', '.$monthLabel : '').'. Indicative.'">
        @if ($enabled && $canExport && ($report['month'] ?? null))
            <x-slot:actions>
                <x-ui.button :href="route('distribution.export.nrw', ['month' => $report['month'], 'region' => $picksRegion ? $regionId : null])" file="xlsx">Excel</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if (! $enabled)
        <x-ui.alert tone="info" role="status" class="dash-row">
            NRW needs both the Distribution and the Commercial module (the water billed comes from Commercial). The Commercial module is switched off, so there is nothing to show.
        </x-ui.alert>
    @else
        @include('livewire.distribution.partials.reach-notice')

        @if ($hasReach)
            <x-ui.card class="dash-row">
                <div class="com-toolbar">
                    @include('livewire.distribution.partials.region-picker')
                    @if (! empty($report['months']))
                        <x-ui.select label="Month" wire:model.live="month">
                            @foreach ($report['months'] as $key)
                                <option value="{{ $key }}">{{ \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif
                </div>
            </x-ui.card>

            @if (empty($report['rows']) || ! $report['month'])
                <x-ui.empty-state icon="droplets" title="Nothing to compare yet." description="NRW needs the supply input volumes of a month and that month's billing upload in Commercial." />
            @else
                <x-ui.card :title="'Districts, '.$monthLabel" class="dash-row">
                    @include('livewire.partials.nrw-table', [
                        'report' => $report,
                        'linkDistrict' => fn (int $id) => route('distribution.district', ['district' => $id, 'year' => substr($report['month'], 0, 4)]),
                    ])
                </x-ui.card>

                @include('livewire.partials.nrw-trend', ['report' => $report, 'trendDistrict' => $district ? (int) $district : null, 'rolling' => (bool) $rolling])
            @endif
        @endif
    @endif
</div>
