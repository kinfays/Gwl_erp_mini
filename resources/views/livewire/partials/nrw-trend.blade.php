{{--
    The 12-month NRW trend (NrwService::report()['trend'], the only calculation), shared by Commercial and Distribution: the
    region (OK districts of each month) or one district. A month that is not OK is a gap with its reason, never a zero. The
    monthly figure is the headline; the 3-month rolling line is optional. The page loads the chart library once (@assets).
    $report, $trendDistrict (int|null), $rolling (bool)
--}}
@php
    $trend = $report['trend'];
    $points = collect($trendDistrict ? ($trend['districts'][$trendDistrict] ?? []) : $trend['region']);
    $labels = $points->map(fn ($p) => \App\Services\Commercial\Period::fromKey($p['month'])->format('M y'))->all();
    $notes = $points->map(fn ($p) => $p['reason'])->all();
    $pctSeries = [['label' => 'NRW %', 'data' => $points->pluck('nrw_pct')->all()]];

    if ($rolling) {
        $pctSeries[] = ['label' => '3-month rolling NRW %', 'data' => $points->pluck('rolling_pct')->all(), 'color' => 'series-3'];
    }

    $m3 = $points->map(fn ($p) => $p['nrw_m3'] === null ? null : round((float) $p['nrw_m3'], 1))->all();
    $whose = $trendDistrict ? collect($report['rows'])->firstWhere('district_id', $trendDistrict)['name'] ?? 'District' : 'Region (OK districts)';
    $gaps = $points->filter(fn ($p) => $p['reason'] !== null);
@endphp
<x-ui.card :title="'Trend: '.$whose" class="dash-row">
    <div class="com-toolbar">
        <x-ui.select label="Show" wire:model.live="district">
            <option value="">Region (OK districts)</option>
            @foreach ($report['rows'] as $row)
                <option value="{{ $row['district_id'] }}">{{ $row['name'] }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.checkbox wire:model.live="rolling" label="Show the 3-month rolling average" />
    </div>
    <div class="grid gap-4 lg:grid-cols-2 mt-2" wire:key="nrw-trend-{{ $report['month'] }}-{{ $trendDistrict ?? 'region' }}-{{ $rolling ? 'r' : 'm' }}">
        <div>
            <h3 class="ui-label">NRW % by month</h3>
            <x-ui.chart type="line" label="NRW % by month" unit="%" :labels="$labels" :series="$pctSeries" :gaps="true" :notes="$notes" :height="240" />
        </div>
        <div>
            <h3 class="ui-label">NRW (m3) by month</h3>
            <x-ui.chart type="bar" label="NRW in cubic metres by month" unit="m3" :labels="$labels" :series="[['label' => 'NRW (m3)', 'data' => $m3]]" :gaps="true" :notes="$notes" :height="240" />
        </div>
    </div>
    @if ($gaps->isNotEmpty())
        <p class="cell-muted mt-2">Gaps: {{ $gaps->map(fn ($p) => \App\Services\Commercial\Period::fromKey($p['month'])->format('M Y').' ('.\Illuminate\Support\Str::before($p['reason'], ':').')')->join('; ') }}.</p>
    @endif
    <p class="cell-muted mt-1">{{ \App\Services\Commercial\NrwService::INDICATIVE }} The rolling average is the NRW of the last three months over their supply, only when all three are OK.@if (! $trendDistrict) The region line adds the OK districts of each month, so the districts in it can change from month to month.@endif</p>
</x-ui.card>
