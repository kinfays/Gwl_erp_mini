{{--
    One big KPI card: actual, monthly target and efficiency with a green / amber / red ring (Private only), and an arrow
    against last month. $kpi (sales|billing|collection), $values (CommercialKpiService row kpis[$kpi]), $hasTargets, $note.
--}}
@php
    $efficiency = $values['efficiency'];
    $tone = $values['tone'];
    $change = $values['change'];
    $circumference = 2 * M_PI * 40;
    $filled = $efficiency === null ? 0 : min(100, max(0, $efficiency)) / 100 * $circumference;
    $fmt = \App\Services\Commercial\Format::class;
    $labels = \App\Services\Commercial\CommercialKpiService::KPIS;
@endphp
<div class="com-kpi">
    @if ($hasTargets)
        <div @class(['com-ring', 'is-'.$tone => $tone]) role="img" aria-label="{{ $labels[$kpi] }} efficiency {{ $fmt::percent($efficiency) }}">
            <svg viewBox="0 0 100 100" aria-hidden="true">
                <circle class="track" cx="50" cy="50" r="40" />
                <circle class="fill" cx="50" cy="50" r="40" stroke-dasharray="{{ round($filled, 2) }} {{ round($circumference, 2) }}" />
            </svg>
            <span class="com-ring-text">{{ $efficiency === null ? '-' : $fmt::percent($efficiency, 0) }}<small>of target</small></span>
        </div>
    @endif
    <div class="com-kpi-body">
        <div class="com-kpi-label">{{ $labels[$kpi] }}</div>
        <div class="com-kpi-value">{{ $fmt::kpi($kpi, $values['actual'], true) }}</div>
        <div class="com-kpi-meta">
            @if ($hasTargets)
                @if ($values['target'] !== null)
                    Target {{ $fmt::kpi($kpi, $values['target'], true) }} a month
                @elseif ($isTotal ?? false)
                    No region target: not every district has one this year
                @else
                    No target set for this year
                @endif
            @endif
        </div>
        <div class="com-kpi-meta">
            @if ($change === null)
                <span class="com-arrow is-flat">No earlier month to compare with</span>
            @else
                <span @class(['com-arrow', 'is-up' => $change > 0, 'is-down' => $change < 0, 'is-flat' => $change == 0])>
                    <x-ui.icon :name="$change > 0 ? 'arrow-up' : ($change < 0 ? 'arrow-down' : 'minus')" class="icon-sm" />
                    {{ $fmt::percent(abs($change)) }}
                </span>
                {{ $change > 0 ? 'more' : ($change < 0 ? 'less' : 'the same') }} than last month
            @endif
        </div>
        @if (! empty($note))
            <div class="com-kpi-meta">{{ $note }}</div>
        @endif
    </div>
</div>
