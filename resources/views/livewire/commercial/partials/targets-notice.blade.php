{{-- "Targets for 2026 have not been set yet" when a view with targets has none at all for the year ($payload: a CommercialKpiService overview / district payload). --}}
@if (($payload['has_targets'] ?? false) && ! ($payload['targets_set'] ?? false))
    <x-ui.alert tone="info" role="status" class="dash-row">
        Targets for {{ $payload['year'] }} have not been set yet, so there is no efficiency.
        <a class="link" href="{{ route('commercial.targets', ['year' => $payload['year']]) }}">See the monthly targets</a>.
    </x-ui.alert>
@endif
