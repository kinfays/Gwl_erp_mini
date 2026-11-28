{{-- Someone who reads more than one region (super_admin; Head Office with the read-all switch on) chooses the region on screen. --}}
@if ($picksRegion)
    <x-ui.select label="Region" wire:model.live="regionId">
        @foreach ($regionChoices as $region)
            <option value="{{ $region->id }}">{{ $region->region_name }}</option>
        @endforeach
    </x-ui.select>
@endif
