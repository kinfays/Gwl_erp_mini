@php($fmt = fn ($value) => \App\Services\Distribution\Volume::format($value))
<div>
    <x-ui.page-header :title="$district->district_name.': supply input volumes'" :description="'The district\'s meter reading at the start and end of every month of '.$year.'. Each month starts where the previous one ended; the volume supplied is worked out for you.'">
        <x-slot:actions>
            @if ($scopeLevel !== \App\Services\Distribution\DistributionScope::DISTRICT)
                <x-ui.button :href="route('distribution.home', array_filter(['region' => $picksRegion ? $district->region_id : null]))" icon="arrow-left">Month view</x-ui.button>
            @endif
            @if ($canExport)
                <x-ui.button :href="route('distribution.export.year', ['district' => $district->id, 'year' => $year])" icon="file-spreadsheet">Export to Excel</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @include('livewire.distribution.partials.reach-notice')

    <x-ui.card class="dash-row">
        <div class="ui-form-grid">
            @if ($districtChoices->count() > 1)
                <x-ui.select label="District" wire:model.live="switchTo">
                    @foreach ($districtChoices as $option)
                        <option value="{{ $option->id }}">{{ $option->district_name }}</option>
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

    @if (! $hasReadings && $canRecord)
        <x-ui.card title="First reading" description="This district has no months yet. Enter its first month, with the meter reading at the start of that month. Every later month starts from the previous month's final reading." class="dash-row">
            <div class="ui-form-grid">
                <x-ui.input label="Month" type="month" wire:model.live="form.period_month" :max="now()->format('Y-m')" />
                <x-ui.input label="Initial volume (m3)" wire:model.live.debounce.400ms="form.initial_volume" inputmode="decimal" placeholder="3,692,194.07" />
                <x-ui.input label="Final volume (m3)" wire:model.live.debounce.400ms="form.final_volume" inputmode="decimal" placeholder="3,747,241.44" />
                <x-ui.field label="Volume supplied (m3)">
                    <p class="num" aria-live="polite">{{ $newPreview['supplied'] !== null ? $fmt($newPreview['supplied']) : '-' }}</p>
                </x-ui.field>
            </div>
            @if ($newPreview['error']) <x-ui.alert tone="warning" role="status">{{ $newPreview['error'] }}</x-ui.alert> @endif
            @error('form.period_month') <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert> @enderror
            <div class="ui-form-actions">
                <x-ui.button variant="primary" icon="check" wire:click="record" loading="record">Save first month</x-ui.button>
            </div>
        </x-ui.card>
    @endif

    @if ($hasReadings && $canRecord && $nextMonth && (int) $nextMonth->year !== (int) $year && ! $nextIsFuture)
        <x-ui.alert tone="info" role="status" class="dash-row">
            The next month to enter is {{ $nextMonth->format('F Y') }}.
            <button type="button" class="link" wire:click="$set('year', {{ $nextMonth->year }})">Show {{ $nextMonth->year }}</button>
        </x-ui.alert>
    @elseif ($hasReadings && $canRecord && $nextIsFuture)
        <x-ui.alert tone="success" role="status" class="dash-row">Up to date. {{ $nextMonth->format('F Y') }} can be entered once it starts.</x-ui.alert>
    @endif

    <x-ui.card :title="$district->district_name.' - '.$year" :padded="false" class="dash-row">
        <x-ui.table :label="'Supply input volumes of '.$district->district_name.' in '.$year" :sticky="false">
            <x-slot:head>
                <tr>
                    <th scope="col">Month</th>
                    <th scope="col" class="num">Initial Volume (m3)</th>
                    <th scope="col" class="num">Final Volume (m3)</th>
                    <th scope="col" class="num">Volume Supplied (month)</th>
                    @if ($canRecord) <th scope="col"><span class="sr-only">Actions</span></th> @endif
                </tr>
            </x-slot:head>

            @foreach ($table['rows'] as $row)
                @php($reading = $row['reading'])
                <tr wire:key="year-row-{{ $row['month']->format('Y-m') }}">
                    <th scope="row" class="nowrap">{{ $row['month']->format('F') }}</th>

                    @if ($reading && $editingId === $reading->id)
                        <td class="num">
                            @if ($editInitial)
                                <x-ui.input wire:model.live.debounce.400ms="edit.initial_volume" inputmode="decimal" aria-label="Initial volume (m3)" />
                            @else
                                {{ $fmt($reading->initial_volume) }}
                            @endif
                        </td>
                        <td class="num"><x-ui.input wire:model.live.debounce.400ms="edit.final_volume" inputmode="decimal" aria-label="Final volume (m3)" /></td>
                        <td class="num" aria-live="polite">{{ $editPreview['supplied'] !== null ? $fmt($editPreview['supplied']) : '-' }}</td>
                        <td class="nowrap">
                            <x-ui.button size="sm" variant="primary" wire:click="saveEdit" loading="saveEdit">Save</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="cancelEdit">Cancel</x-ui.button>
                        </td>
                    @elseif ($reading)
                        <td class="num">{{ $fmt($reading->initial_volume) }}</td>
                        <td class="num">{{ $fmt($reading->final_volume) }}</td>
                        <td class="num">{{ $fmt($reading->volume_supplied) }}</td>
                        @if ($canRecord)
                            <td class="nowrap">
                                @if ($row['is_latest'])
                                    <x-ui.button size="sm" wire:click="startEdit({{ $reading->id }})">Edit</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="startVoid({{ $reading->id }})">Void</x-ui.button>
                                @endif
                            </td>
                        @endif
                    @elseif ($row['is_next'] && $canRecord && $hasReadings)
                        <td class="num">{{ $fmt($prefill) }}</td>
                        <td class="num"><x-ui.input wire:model.live.debounce.400ms="form.final_volume" inputmode="decimal" :aria-label="'Final volume (m3) for '.$row['month']->format('F Y')" placeholder="Final reading" /></td>
                        <td class="num" aria-live="polite">{{ $newPreview['supplied'] !== null ? $fmt($newPreview['supplied']) : '-' }}</td>
                        <td class="nowrap"><x-ui.button size="sm" variant="primary" icon="check" wire:click="record" loading="record">Save</x-ui.button></td>
                    @else
                        <td class="num cell-muted" colspan="3">Not yet recorded</td>
                        @if ($canRecord) <td></td> @endif
                    @endif
                </tr>
            @endforeach

            <tr class="font-semibold">
                <th scope="row">Total {{ $year }}</th>
                <td></td>
                <td class="cell-muted">{{ $table['recorded'] }} of 12 months recorded</td>
                <td class="num">{{ $table['total'] !== null ? $fmt($table['total']) : 'Not yet recorded' }}</td>
                @if ($canRecord) <td></td> @endif
            </tr>
        </x-ui.table>

        <div class="p-4 space-y-2">
            @if ($hasReadings && ! $editingId && $newPreview['error']) <x-ui.alert tone="warning" role="status">{{ $newPreview['error'] }}</x-ui.alert> @endif
            @if ($editPreview && $editPreview['error']) <x-ui.alert tone="warning" role="status">{{ $editPreview['error'] }}</x-ui.alert> @endif
            @foreach (array_merge($hasReadings ? ['form.final_volume', 'form.period_month'] : ['form.initial_volume', 'form.final_volume'], ['edit.initial_volume', 'edit.final_volume', 'edit.reading', 'edit.conflict']) as $key)
                @error($key) <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert> @enderror
            @endforeach
            <p class="cell-muted">Volumes in cubic metres, shown to 2 decimals and kept to 3. Only the latest month can be changed or voided, so the months stay continuous.</p>
        </div>
    </x-ui.card>

    @if ($voidingId)
        <x-ui.modal title="Void this month" description="The month stays on record, marked voided, with your reason, and can then be entered again. Only the district's latest month can be voided." close="cancelVoid">
            <x-ui.textarea label="Reason" wire:model.defer="voidReason" rows="3" maxlength="500" />
            @foreach (['void.reason', 'void.reading', 'void.conflict'] as $key)
                @error($key) <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert> @enderror
            @endforeach
            <x-slot:footer>
                <x-ui.button wire:click="cancelVoid">Cancel</x-ui.button>
                <x-ui.button variant="danger-solid" wire:click="confirmVoid" loading="confirmVoid">Void month</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
