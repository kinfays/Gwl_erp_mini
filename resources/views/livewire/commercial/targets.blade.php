@php
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $volume = fn ($m3) => \App\Services\Commercial\Volume::format($m3, 0);
@endphp
<div>
    <x-ui.page-header title="Yearly targets" description="Type the Private (service category 611) target of each district for the whole year. The monthly target is the yearly one divided by 12. Leave a box empty when there is no target: it is then shown as blank, never as zero." />

    <x-ui.card class="dash-row">
        <div class="ui-form-grid">
            @if ($picksRegion)
                <x-ui.select label="Region" wire:model.live="regionId">
                    @foreach ($writableRegions as $region)
                        <option value="{{ $region->id }}">{{ $region->region_name }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            <x-ui.select label="Year" wire:model.live="year">
                @foreach ($years as $option)
                    <option value="{{ $option }}">{{ $option }}</option>
                @endforeach
            </x-ui.select>
        </div>
    </x-ui.card>

    <form wire:submit="save">
        <x-ui.card :title="'Targets for '.$year" :padded="false" class="dash-row">
            <x-ui.table :label="'Yearly Private targets by district for '.$year" :sticky="false">
                <x-slot:head>
                    <tr>
                        <th scope="col">District</th>
                        <th scope="col" class="num">Sales (m3 a year)</th>
                        <th scope="col" class="num">Billing (GH¢ a year)</th>
                        <th scope="col" class="num">Collection (GH¢ a year)</th>
                    </tr>
                </x-slot:head>

                @forelse ($districts as $district)
                    <tr wire:key="target-{{ $district->id }}">
                        <th scope="row">{{ $district->district_name }}</th>
                        @foreach (['sales' => 'Sales target (m3)', 'billing' => 'Billing target (GH¢)', 'collection' => 'Collection target (GH¢)'] as $field => $aria)
                            <td class="num">
                                <x-ui.input wire:model="rows.{{ $district->id }}.{{ $field }}" inputmode="decimal" :aria-label="$aria.' for '.$district->district_name" placeholder="No target" />
                                @error('rows.'.$district->id.'.'.$field) <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <x-ui.empty-row :colspan="4" icon="target" title="There are no districts in this region to set targets for." />
                @endforelse

                @if ($districts->isNotEmpty())
                    <tr class="font-semibold">
                        <th scope="row">Region total</th>
                        <td class="num">{{ $totals['sales'] !== null ? $volume($totals['sales']) : 'Not every district has a target' }}</td>
                        <td class="num">{{ $totals['billing'] !== null ? $money($totals['billing']) : 'Not every district has a target' }}</td>
                        <td class="num">{{ $totals['collection'] !== null ? $money($totals['collection']) : 'Not every district has a target' }}</td>
                    </tr>
                @endif
            </x-ui.table>
            <div class="p-4 flex flex-wrap items-center justify-between gap-3">
                <p class="cell-muted">The region total is the sum of the districts and is shown only when every district has a target. A year without a target never borrows last year's.</p>
                @if ($districts->isNotEmpty())
                    <x-ui.button type="submit" variant="primary" icon="check" loading="save">Save targets</x-ui.button>
                @endif
            </div>
        </x-ui.card>
    </form>
</div>
