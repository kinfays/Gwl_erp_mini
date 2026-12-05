{{-- The Overview / Dashboard / Breakdown tabs of Commercial > Overview: plain links (the tab lives in the URL, `?tab=dashboard`), the active one
     marked aria-current. The sidebar's Overview item stays active on both (same route). Each link keeps its own tab's choices. --}}
@php
    $common = array_filter(['segment' => ($segment ?? 'private') === 'private' ? null : $segment]);
    $tabLinks = [
        'overview' => route('commercial.home', $common + array_filter(['month' => $month ?? null])),
        'dashboard' => route('commercial.home', ['tab' => 'dashboard'] + $common + array_filter(['from' => $from ?? null, 'to' => $to ?? null, 'district' => $district ?? null])),
        'breakdown' => route('commercial.home', ['tab' => 'breakdown'] + $common + array_filter(['month' => $month ?? null, 'district' => $district ?? null])),
    ];
    // The Breakdown tab reads customer rows: only for holders of commercial.view_customers.
    $visibleTabs = array_filter(\App\Livewire\Commercial\Overview::TABS, fn ($key) => $key !== 'breakdown' || ($seesCustomers ?? false), ARRAY_FILTER_USE_KEY);
@endphp
<nav class="com-tabs" aria-label="Commercial overview views">
    @foreach ($visibleTabs as $key => $label)
        <a href="{{ $tabLinks[$key] }}" @class(['com-tab', 'is-active' => $tab === $key]) @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
