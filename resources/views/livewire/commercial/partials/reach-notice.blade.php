{{-- Why there is nothing here, or why the screen is read-only. The reach itself is CommercialScope's. --}}
@if (! $hasReach)
    <x-ui.alert tone="warning" role="status" class="dash-row">
        @if ($scopeLevel === \App\Services\Commercial\CommercialScope::HEAD_OFFICE)
            Head Office does not see the Commercial figures of the regions. Each regional office uploads and follows its own.
        @else
            Your account has no region or district (an employee record with one), so there is nothing in Commercial for you here. Ask an administrator.
        @endif
    </x-ui.alert>
@elseif ($scopeLevel === \App\Services\Commercial\CommercialScope::HEAD_OFFICE)
    <x-ui.alert tone="info" role="status" class="dash-row">
        Head Office can view the figures of every region but not upload or change anything.
    </x-ui.alert>
@elseif ($scopeLevel === \App\Services\Commercial\CommercialScope::DISTRICT)
    <x-ui.alert tone="info" role="status" class="dash-row">
        You are seeing your own district. The regional office uploads the monthly billing report and sets the targets.
    </x-ui.alert>
@endif
