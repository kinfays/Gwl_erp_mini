{{-- Region (super_admin / Head Office reading every region), month (uploaded months only) and the Private / Others / All switch. --}}
<x-ui.card class="dash-row">
    <div class="com-toolbar">
        @if ($picksRegion)
            <x-ui.select label="Region" wire:model.live="regionId">
                @foreach ($regionChoices as $region)
                    <option value="{{ $region->id }}">{{ $region->region_name }}</option>
                @endforeach
            </x-ui.select>
        @endif
        @if (! empty($months))
            <x-ui.select label="Month" wire:model.live="month">
                @foreach ($months as $key)
                    <option value="{{ $key }}">{{ \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) }}</option>
                @endforeach
            </x-ui.select>
        @endif
        @if ($showSegments ?? true)
            <div class="ui-field">
                <span class="ui-label" aria-hidden="true">Customers</span>
                <x-ui.segmented label="Which customers" wire:model.live="segment" :options="['private' => 'Private (611)', 'others' => 'Others', 'all' => 'All']" />
            </div>
        @endif
    </div>
    @if (($segment ?? 'private') !== 'private' && ($showSegments ?? true))
        <p class="cell-muted mt-2">Targets are set for Private customers only, so efficiency is shown on the Private view only. Here you see the actual figures and the ratios.</p>
    @endif
</x-ui.card>
