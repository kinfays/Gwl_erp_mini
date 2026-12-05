{{-- Region (super_admin / Head Office reading every region), month (uploaded months only; or a screen's own `$toolbarExtra`) and the Private / Government (MDAs) / All
     switch, with a "What is in ...?" note listing the categories of the chosen group (CategoryGroups, the only mapping). --}}
@php
    $chosen = \App\Services\Commercial\Vocabulary::segment($segment ?? 'private');
    $groups = array_map(fn ($segment) => \App\Services\Commercial\Vocabulary::segmentLabel($segment), \App\Services\Commercial\CategoryGroups::countedSegments());
@endphp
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
        @isset($toolbarExtra)
            {{-- A screen's own choices (the Dashboard's From / To period and District select). --}}
            @include($toolbarExtra)
        @endisset
        @if ($showSegments ?? true)
            <div class="ui-field">
                <span class="ui-label" aria-hidden="true">Customers</span>
                <x-ui.segmented label="Which customers" wire:model.live="segment" :options="\App\Services\Commercial\Vocabulary::SEGMENTS" />
            </div>
            <details class="com-group-note" wire:key="group-note-{{ $chosen }}">
                <summary class="link">What is in {{ \App\Services\Commercial\Vocabulary::segmentLabel($chosen) }}?</summary>
                <div class="com-group-note-body">
                    @if ($chosen === 'all')
                        <p>All is {{ implode(' + ', $groups) }} together: every counted customer. It is the same as the Total used by the targets.</p>
                    @else
                        <ul>
                            @foreach (\App\Services\Commercial\CategoryGroups::categoriesOf($chosen) as $category)
                                <li>{{ $category['name'] }} ({{ $category['code'] }})@if (! $category['confirmed']) <span class="cell-muted">, not yet assigned to a group</span>@endif</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </details>
        @endif
    </div>
    @if ($chosen === 'all' && ($showSegments ?? true))
        <p class="cell-muted mt-2">All is Private + Government (MDAs). Its target and efficiency are the Total (Private + Government).</p>
    @endif
</x-ui.card>
