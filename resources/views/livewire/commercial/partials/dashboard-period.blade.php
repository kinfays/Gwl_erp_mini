{{-- The Dashboard's report period (From / To: uploaded months only, DashboardService::period() validates them) and, for people
     who read a whole region, the District select (re-resolved inside CommercialScope's reach on the server: 404 outside). --}}
@php $ascending = array_reverse($periodMonths ?? []); @endphp
@if ($ascending !== [])
    <x-ui.select label="From" wire:model.live="from" id="dash-from">
        @foreach ($ascending as $key)
            <option value="{{ $key }}">{{ \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) }}</option>
        @endforeach
    </x-ui.select>
    <x-ui.select label="To" wire:model.live="to" id="dash-to">
        @foreach ($ascending as $key)
            <option value="{{ $key }}">{{ \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($key)) }}</option>
        @endforeach
    </x-ui.select>
@endif
@if ($readsRegion && count($districtChoices) > 1)
    <x-ui.select label="District" wire:model.live="district" id="dash-district">
        <option value="">All districts</option>
        @foreach ($districtChoices as $id => $name)
            <option value="{{ $id }}">{{ $name }}</option>
        @endforeach
    </x-ui.select>
@endif
