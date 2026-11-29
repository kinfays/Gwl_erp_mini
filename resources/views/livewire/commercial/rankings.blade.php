@php
    $fmt = \App\Services\Commercial\Format::class;
    $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
@endphp
<div>
    <x-ui.page-header title="Where you stand" :description="'How the districts'.($ranking['region_name'] ?? null ? ' of '.$ranking['region_name'] : '').' compare on sales, billing and collection against their monthly targets'.($monthLabel ? ', '.$monthLabel : '').'. Choose Private, Government (MDAs) or their Total.'">
        @if ($ranking && $canExport && ! empty($ranking['kpis']))
            <x-slot:actions>
                <x-ui.button :href="route('commercial.export', ['report' => 'rankings', 'format' => 'xlsx', 'month' => $context['month'], 'group' => $group, 'region' => $picksRegion ? $regionId : null])" file="xlsx">Excel</x-ui.button>
                <x-ui.button :href="route('commercial.export', ['report' => 'rankings', 'format' => 'pdf', 'month' => $context['month'], 'group' => $group, 'region' => $picksRegion ? $regionId : null])" file="pdf">PDF</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar', ['showSegments' => false])

        <x-ui.card class="dash-row">
            <div class="ui-field">
                <span class="ui-label" aria-hidden="true">Rank on</span>
                <x-ui.segmented label="Which group to rank on" wire:model.live="group" :options="$groups" />
            </div>
            @if ($group === 'all')
                <p class="cell-muted mt-2">Total is Private + Government (MDAs): its actual and its target. Others is not included.</p>
            @endif
        </x-ui.card>

        @if (! $ranking || empty($ranking['kpis']))
            <x-ui.empty-state icon="trophy" title="No month has been uploaded yet." />
        @else
            <div class="grid gap-4 lg:grid-cols-3 dash-row">
                @foreach (\App\Services\Commercial\CommercialKpiService::KPIS as $key => $label)
                    @php
                        $board = $ranking['kpis'][$key];
                        $podium = collect($board['rows'])->filter(fn ($row) => $row['rank'] !== null && $row['rank'] <= 3)->take(3)->values();
                        // Podium order on screen: 2nd, 1st, 3rd.
                        $ordered = collect([$podium->get(1), $podium->get(0), $podium->get(2)])->filter();
                    @endphp
                    <x-ui.card :title="$label">
                        @if ($board['sentence'])
                            <p class="dash-row"><strong>{{ $board['sentence'] }}</strong></p>
                        @endif

                        @if ($podium->isNotEmpty())
                            <div class="com-podium dash-row" aria-label="Top three on {{ strtolower($label) }}">
                                @foreach ($ordered as $row)
                                    <div @class(['com-podium-step', 'place-'.$row['rank'], 'is-you' => $row['is_you']])>
                                        <div class="com-podium-rank">{{ $rankingService->ordinal($row['rank']) }}</div>
                                        <div><strong>{{ $row['name'] }}</strong></div>
                                        <div>{{ $fmt::percent($row['efficiency'], 0) }}</div>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <x-ui.table :label="'Districts ranked on '.strtolower($label)" :sticky="false" dense>
                            <x-slot:head>
                                <tr>
                                    <th scope="col" class="num">Rank</th>
                                    <th scope="col">District</th>
                                    <th scope="col" class="num">Actual ({{ $groups[$group] }})</th>
                                    <th scope="col" class="num">Efficiency</th>
                                </tr>
                            </x-slot:head>
                            @foreach ($board['rows'] as $row)
                                <tr @class(['com-you' => $row['is_you']])>
                                    <td class="num">{{ $row['rank'] ?? '-' }}</td>
                                    <th scope="row">{{ $row['name'] }} @if ($row['is_you']) <x-ui.badge tone="primary">You</x-ui.badge> @endif</th>
                                    <td class="num">{{ $fmt::kpi($key, $row['actual'], true) }}</td>
                                    <td class="num">{{ $row['efficiency'] === null ? 'No target' : $fmt::percent($row['efficiency']) }}</td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                        @if ($board['unranked'] > 0)
                            <p class="cell-muted mt-2">{{ $board['unranked'] }} {{ \Illuminate\Support\Str::plural('district', $board['unranked']) }} without a {{ $groups[$group] }} target {{ $board['unranked'] === 1 ? 'is' : 'are' }} shown by actual only, without a rank.</p>
                        @endif
                    </x-ui.card>
                @endforeach
            </div>
            <p class="cell-muted">Efficiency is the actual against the month's target (one monthly value for every month of the year). Districts with the same efficiency share a rank.</p>
        @endif
    @endif
</div>
