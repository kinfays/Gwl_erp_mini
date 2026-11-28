{{-- Why there is nothing here, or why there are no entry controls. The reach itself is DistributionScope's. --}}
@if (! $hasReach)
    <x-ui.alert tone="warning" role="status" class="dash-row">
        Your account has no region or district (an employee record with one), so there is nothing in Distribution for you here. Ask an administrator.
    </x-ui.alert>
@elseif ($scopeLevel === \App\Services\Distribution\DistributionScope::HEAD_OFFICE)
    <x-ui.alert tone="info" role="status" class="dash-row">
        Head Office can view Distribution but not record or change anything. Each regional office records the supply input volumes of its districts.
    </x-ui.alert>
@elseif ($scopeLevel === \App\Services\Distribution\DistributionScope::DISTRICT)
    <x-ui.alert tone="info" role="status" class="dash-row">
        You are seeing your own district. The regional Distribution Officer records its supply input volumes.
    </x-ui.alert>
@endif
