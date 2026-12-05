{{-- The District select of the Overview's Dashboard and Breakdown tabs, for people who read a whole region ($readsRegion); the
     choice is re-resolved inside CommercialScope's reach on the server (404 outside). --}}
@if ($readsRegion && count($districtChoices) > 1)
    <x-ui.select label="District" wire:model.live="district" id="dash-district">
        <option value="">All districts</option>
        @foreach ($districtChoices as $id => $name)
            <option value="{{ $id }}">{{ $name }}</option>
        @endforeach
    </x-ui.select>
@endif
