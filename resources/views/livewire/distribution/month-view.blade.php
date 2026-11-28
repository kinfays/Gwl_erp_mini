@php
    $fmt = fn ($value) => \App\Services\Distribution\Volume::format($value);
    $monthLabel = $table['month']->format('F Y');
@endphp
<div>
    <x-ui.page-header title="Supply Input Volumes: month view" description="Every district's meter reading at the start and end of the month. Each district's month starts where its previous month ended; the volume supplied is worked out for you.">
        @if ($canExport && $hasReach && $table['count'] > 0)
            <x-slot:actions>
                <x-ui.button :href="route('distribution.export.month', array_filter(['year' => $year, 'month' => $month, 'region' => $picksRegion ? $regionId : null]))" icon="file-spreadsheet">Export to Excel</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @include('livewire.distribution.partials.reach-notice')

    @if ($hasReach)
        <x-ui.card class="dash-row">
            <div class="ui-form-grid">
                @include('livewire.distribution.partials.region-picker')
                <x-ui.select label="Year" wire:model.live="year">
                    @foreach ($years as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select label="Month" wire:model.live="month">
                    @foreach ($monthNames as $number => $name)
                        <option value="{{ $number }}">{{ $name }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.card>

        <x-ui.card :title="($regionName ? $regionName.' - ' : '').$monthLabel" :padded="false" class="dash-row">
            <x-ui.table :label="'Supply input volumes by district for '.$monthLabel" :sticky="false">
                <x-slot:head>
                    <tr>
                        <th scope="col">District</th>
                        <th scope="col" class="num">Initial Volume (m3)</th>
                        <th scope="col" class="num">Final Volume (m3)</th>
                        <th scope="col" class="num">Volume Supplied (m3)</th>
                        <th scope="col">Status</th>
                        @if ($canRecord) <th scope="col"><span class="sr-only">Actions</span></th> @endif
                    </tr>
                </x-slot:head>

                @forelse ($table['rows'] as $row)
                    @php
                        $district = $row['district'];
                        $reading = $row['reading'];
                        $open = $canRecord && in_array($row['state'], [\App\Services\Distribution\SivService::OPEN, \App\Services\Distribution\SivService::OPEN_FIRST], true);
                        $key = 'entries.'.$district->id;
                        $preview = $previews[$district->id] ?? null;
                    @endphp
                    <tr wire:key="month-row-{{ $district->id }}">
                        <th scope="row">
                            <a class="link" href="{{ route('distribution.district', ['district' => $district->id, 'year' => $year]) }}">{{ $district->district_name }}</a>
                        </th>

                        @if ($reading)
                            <td class="num">{{ $fmt($reading->initial_volume) }}</td>
                            <td class="num">{{ $fmt($reading->final_volume) }}</td>
                            <td class="num">{{ $fmt($reading->volume_supplied) }}</td>
                            <td><x-ui.badge tone="success">Entered</x-ui.badge></td>
                        @elseif ($open)
                            <td class="num">
                                @if ($row['state'] === \App\Services\Distribution\SivService::OPEN)
                                    {{ $fmt($row['prefill']) }}
                                @else
                                    <x-ui.input wire:model.live.debounce.400ms="{{ $key }}.initial" inputmode="decimal" :aria-label="'Initial volume (m3) for '.$district->district_name" placeholder="First reading" />
                                @endif
                            </td>
                            <td class="num"><x-ui.input wire:model.live.debounce.400ms="{{ $key }}.final" inputmode="decimal" :aria-label="'Final volume (m3) for '.$district->district_name" placeholder="Final reading" /></td>
                            <td class="num" aria-live="polite">{{ $preview && $preview['supplied'] !== null ? $fmt($preview['supplied']) : '-' }}</td>
                            <td>
                                <x-ui.badge tone="warning">Not entered</x-ui.badge>
                                @if ($row['state'] === \App\Services\Distribution\SivService::OPEN_FIRST)
                                    <div class="cell-muted">First reading: type the Initial too.</div>
                                @endif
                            </td>
                        @else
                            <td class="num cell-muted">Not yet recorded</td>
                            <td class="num cell-muted">Not yet recorded</td>
                            <td class="num cell-muted">Not yet recorded</td>
                            <td>
                                <x-ui.badge>Not entered</x-ui.badge>
                                @if ($row['message']) <div class="cell-muted">{{ $row['message'] }}</div> @endif
                            </td>
                        @endif

                        @if ($canRecord)
                            <td class="nowrap">
                                @if ($open)
                                    <x-ui.button size="sm" variant="primary" icon="check" wire:click="save({{ $district->id }})" loading="save">Save</x-ui.button>
                                @endif
                            </td>
                        @endif
                    </tr>
                    @if ($open && (($preview['error'] ?? null) || $errors->has($key.'.*')))
                        <tr wire:key="month-row-{{ $district->id }}-errors">
                            <td colspan="{{ $canRecord ? 6 : 5 }}">
                                @if ($preview['error'] ?? null) <x-ui.alert tone="warning" role="status">{{ $preview['error'] }}</x-ui.alert> @endif
                                @foreach (['final_volume', 'initial_volume', 'period_month'] as $field)
                                    @error($key.'.'.$field) <x-ui.alert tone="danger" role="alert">{{ $district->district_name }}: {{ $message }}</x-ui.alert> @enderror
                                @endforeach
                            </td>
                        </tr>
                    @endif
                @empty
                    <x-ui.empty-row :colspan="$canRecord ? 6 : 5" icon="gauge" title="No districts to show." />
                @endforelse

                @if ($table['count'] > 0)
                    <tr class="font-semibold">
                        <th scope="row">Total supplied</th>
                        <td></td>
                        <td></td>
                        <td class="num">{{ $table['total'] !== null ? $fmt($table['total']) : 'Not yet recorded' }}</td>
                        <td class="cell-muted">{{ $table['entered'] }} of {{ $table['count'] }} districts entered</td>
                        @if ($canRecord) <td></td> @endif
                    </tr>
                @endif
            </x-ui.table>
            <div class="p-4">
                <p class="cell-muted">Volumes in cubic metres, shown to 2 decimals and kept to 3. A district that has not been entered is not counted as zero. Open a district to see its year and to change or void its latest month.</p>
            </div>
        </x-ui.card>
    @endif
</div>
