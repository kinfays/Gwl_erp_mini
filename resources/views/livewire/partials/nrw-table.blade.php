{{--
    The NRW district table of one month (NrwService::report(), the only calculation), shared by Commercial and Distribution.
    It lays out only what the payload carries: the Distribution payload has no money and no estimated share at all.
    OK districts first, then the region total (OK districts only), then the districts that are not OK with their status.
    $report, $linkDistrict (callable(int): ?string, or null)
--}}
@php
    $nrw = \App\Services\Commercial\NrwService::class;
    $vol = fn ($v) => $v === null ? '-' : \App\Services\Commercial\Volume::format($v);
    $pct = fn ($v) => $v === null ? '-' : \App\Services\Commercial\Format::percent($v);
    $money = (bool) ($report['money'] ?? false) && ($report['reach'] ?? null) === $nrw::REACH_COMMERCIAL;
    $estimated = (bool) ($report['estimated'] ?? false) && ($report['reach'] ?? null) === $nrw::REACH_COMMERCIAL;
    $tones = [$nrw::OK => 'success', $nrw::NO_SUPPLY => 'muted', $nrw::NO_BILLING => 'muted', $nrw::SUPPLY_NOT_POSITIVE => 'warning', $nrw::READING_GAP => 'warning'];
    $rows = collect($report['rows']);
    $ok = $rows->where('status', $nrw::OK)->values();
    $others = $rows->where('status', '!=', $nrw::OK)->values();
    $total = $report['total'];
    $columns = 7 + ($estimated ? 1 : 0) + ($money ? 2 : 0);
@endphp
<x-ui.table :label="'Non-revenue water by district, '.\App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($report['month']))" :sticky="false" dense>
    <x-slot:head>
        <tr>
            <th scope="col">District</th>
            <th scope="col" class="num">Supplied (m3)</th>
            <th scope="col" class="num">Billed, all customers (m3)</th>
            <th scope="col" class="num">NRW (m3)</th>
            <th scope="col" class="num">NRW %</th>
            <th scope="col" class="num">Billed per 100 m3 supplied</th>
            @if ($estimated)
                <th scope="col" class="num" title="Share of customers billed on an estimate (either estimate): a high share means the billed side is itself uncertain">Billed on an estimate</th>
            @endif
            @if ($money)
                <th scope="col" class="num">Billed rate (GH¢ per m3)</th>
                <th scope="col" class="num">Value of water lost (GH¢)</th>
            @endif
            <th scope="col">Status</th>
            <th scope="col">Note</th>
        </tr>
    </x-slot:head>

    @foreach ([['rows' => $ok, 'total' => false], ['rows' => collect([$total]), 'total' => true], ['rows' => $others, 'total' => false]] as $group)
        @if ($group['total'])
            <tr class="com-total-row">
                <th scope="row">Region total ({{ $total['ok_count'] }} of {{ $total['count'] }} {{ \Illuminate\Support\Str::plural('district', $total['count']) }} OK)</th>
                <td class="num">{{ $vol($total['supplied_m3']) }}</td>
                <td class="num">{{ $vol($total['billed_m3']) }}</td>
                <td class="num">{{ $vol($total['nrw_m3']) }}</td>
                <td class="num"><strong>{{ $pct($total['nrw_pct']) }}</strong></td>
                <td class="num">{{ $pct($total['billed_per_100_supplied']) }}</td>
                @if ($estimated)
                    <td class="num">{{ $pct($total['estimated_share'] ?? null) }}</td>
                @endif
                @if ($money)
                    <td class="num">{{ ($total['billed_rate'] ?? null) === null ? '-' : \App\Services\Commercial\Money::format($total['billed_rate']) }}</td>
                    <td class="num">{{ ($total['value_lost'] ?? null) === null ? '-' : \App\Services\Commercial\Money::format($total['value_lost']) }}</td>
                @endif
                <td colspan="2" class="cell-muted">{{ $total['ok_count'] > 0 ? 'OK districts only' : 'No district is OK this month' }}</td>
            </tr>
            @if ($others->isNotEmpty())
                <tr><th scope="rowgroup" colspan="{{ $columns + 1 }}" class="cell-muted">Not in the total</th></tr>
            @endif
        @else
            @foreach ($group['rows'] as $row)
                @php $href = $linkDistrict ? $linkDistrict($row['district_id']) : null; @endphp
                <tr wire:key="nrw-row-{{ $row['district_id'] }}">
                    <th scope="row">@if ($href)<a class="link" href="{{ $href }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</th>
                    <td class="num">{{ $vol($row['supplied_m3']) }}</td>
                    <td class="num">{{ $vol($row['billed_m3']) }}</td>
                    <td class="num">{{ $vol($row['nrw_m3']) }}</td>
                    <td class="num"><strong>{{ $pct($row['nrw_pct']) }}</strong></td>
                    <td class="num">{{ $pct($row['billed_per_100_supplied']) }}</td>
                    @if ($estimated)
                        <td class="num">{{ $pct($row['estimated_share'] ?? null) }}</td>
                    @endif
                    @if ($money)
                        <td class="num">{{ ($row['billed_rate'] ?? null) === null ? '-' : \App\Services\Commercial\Money::format($row['billed_rate']) }}</td>
                        <td class="num">{{ ($row['value_lost'] ?? null) === null ? '-' : \App\Services\Commercial\Money::format($row['value_lost']) }}</td>
                    @endif
                    <td><x-ui.status-pill :status="$row['status']" :label="$nrw::STATUS_LABELS[$row['status']]" :tone="$tones[$row['status']]" /></td>
                    <td class="cell-muted">
                        @if ($row['status'] !== $nrw::OK){{ $nrw::STATUS_REASONS[$row['status']] }}@endif
                        @if ($row['negative']) <x-ui.badge tone="warning">{{ $nrw::NEGATIVE_NOTE }}</x-ui.badge>@endif
                    </td>
                </tr>
            @endforeach
        @endif
    @endforeach
</x-ui.table>
<p class="cell-muted mt-2">
    {{ $nrw::INDICATIVE }} Supplied is the Supply Input Volume recorded in Distribution; billed is the volume billed to all customers
    (Private, Government (MDAs) and Others). NRW % = (supplied - billed) / supplied. The region total adds the OK districts only;
    the districts under it are shown with their status and are not ranked. "-" means no figure, not zero. There is no NRW target.
    @if ($money) The value of water lost is NRW x the district's average billed rate (billing / billed m3), only when both are above zero. @endif
</p>
