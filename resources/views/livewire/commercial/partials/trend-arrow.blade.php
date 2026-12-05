{{-- A trend arrow, written AFTER the value it belongs to: $arrow is up | down | steady | null (TrendService::arrow()); for
     Sales, Billing, Collection and efficiency up is good (green) and down is bad (red). Nothing is worked out here. --}}
@if (($arrow ?? null) !== null)
    <span @class(['com-arrow', 'com-trend-arrow', 'is-up' => $arrow === 'up', 'is-down' => $arrow === 'down', 'is-flat' => $arrow === 'steady'])
        role="img" aria-label="{{ $arrow === 'up' ? 'going up' : ($arrow === 'down' ? 'going down' : 'steady') }}">
        <x-ui.icon :name="$arrow === 'up' ? 'arrow-up' : ($arrow === 'down' ? 'arrow-down' : 'minus')" class="icon-sm" />
    </span>
@endif
