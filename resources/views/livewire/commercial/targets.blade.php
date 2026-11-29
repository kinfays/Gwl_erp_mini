@php
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $volume = fn ($m3) => \App\Services\Commercial\Volume::typedText($m3);
    $show = fn ($field, $value) => $value === null ? '' : ($field === 'sales' ? $volume($value) : $money($value));
    $kpis = ['sales' => 'Sales (m3 a month)', 'billing' => 'Billing (GH¢ a month)', 'collection' => 'Collection (GH¢ a month)'];
    $short = ['sales' => 'Sales', 'billing' => 'Billing', 'collection' => 'Collection'];
    $scale = ['sales' => 3, 'billing' => 2, 'collection' => 2];
    $groups = [\App\Services\Commercial\Vocabulary::PRIVATE => 'Private', \App\Services\Commercial\Vocabulary::MDA => 'Government (MDAs)'];
    $missingText = fn (array $missing) => count($missing) === 2 ? 'No targets' : (in_array('mda', $missing, true) ? 'Government target missing' : 'Private target missing');
@endphp
<div
    x-data="{
        dirty: false,
        parse(text, scale) {
            text = String(text ?? '').trim().replace(/ /g, ' ');
            if (text === '') return '';
            if (! /^(\d+|\d{1,3}([, ]\d{3})+)(\.\d+)?$/.test(text)) return null;
            let [whole, fraction = ''] = text.replace(/[ ,]/g, '').split('.');
            if (fraction.length > scale) return null;
            return BigInt(whole + fraction.padEnd(scale, '0'));
        },
        format(units, scale) {
            let text = units.toString().padStart(scale + 1, '0');
            let whole = text.slice(0, text.length - scale).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            let fraction = text.slice(text.length - scale);
            if (scale === 3) { fraction = fraction.replace(/0+$/, ''); return fraction ? whole + '.' + fraction : whole; }
            return whole + '.' + fraction;
        },
        {{-- Changing the year or the region with unsaved values asks first (the old values are then thrown away). --}}
        leave(event, property, current) {
            if (this.dirty && ! confirm('Some targets are not saved yet. Leave them and change the ' + (property === 'year' ? 'year' : 'region') + '?')) {
                event.target.value = current;
                return;
            }
            this.dirty = false;
            this.$wire.set(property, event.target.value);
        },
        {{-- Two amounts typed differently ("1,250,000" and "1250000.00") are the same amount. --}}
        sameAmount(a, b) {
            let x = this.parse(a, 2), y = this.parse(b, 2);
            if (x === null || y === null) return String(a ?? '').trim() === String(b ?? '').trim();
            return x === y;
        },
        {{-- Collection follows Billing while it is empty or still equal to the Billing value it was filled with; once someone types another collection figure it is left alone. Nothing is saved until Save. --}}
        follows(collection, oldBilling) {
            return String(collection ?? '').trim() === '' || this.sameAmount(collection, oldBilling);
        },
        billingTyped(districtId, segment, input) {
            let row = this.$wire.rows[districtId]?.[segment];
            if (row && this.follows(row.collection, input.dataset.before ?? '')) {
                this.$wire.$set('rows.' + districtId + '.' + segment + '.collection', input.value, false);
            }
            input.dataset.before = input.value;
        },
        {{-- Display only, while typing: the saved Total is CommercialKpiService's (shown after Save). --}}
        total(a, b, scale) {
            let x = this.parse(a, scale), y = this.parse(b, scale);
            if (x === null || y === null || x === 0n || y === 0n) return { monthly: 'Check the numbers', year: '' };
            if (x === '' && y === '') return { monthly: 'No targets', year: '' };
            if (y === '') return { monthly: 'Government target missing', year: '' };
            if (x === '') return { monthly: 'Private target missing', year: '' };
            return { monthly: this.format(x + y, scale), year: 'Year (x12) ' + this.format((x + y) * 12n, scale) };
        },
    }"
    x-on:targets-saved.window="dirty = false"
    x-on:targets-changed.window="dirty = true"
    x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }"
>
    <x-ui.page-header :title="'Monthly targets for '.$year" :description="'One monthly target per district for each figure and group. It is the target of every month of '.$year.'; the year\'s target is that value x 12. Leave a box empty for no target: it is then shown as blank, never as zero.'" />

    @include('livewire.commercial.partials.reach-notice')

    <x-ui.card class="dash-row">
        <div class="com-toolbar">
            @if ($picksRegion)
                <x-ui.select label="Region" id="target-region" x-on:change="leave($event, 'regionId', '{{ $regionId }}')">
                    @foreach ($regionChoices as $choice)
                        <option value="{{ $choice->id }}" @selected((int) $choice->id === (int) $regionShown)>{{ $choice->region_name }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            <x-ui.select label="Year" id="target-year" x-on:change="leave($event, 'year', '{{ $year }}')">
                @foreach ($years as $option)
                    <option value="{{ $option }}" @selected((int) $option === (int) $year)>{{ $option }}</option>
                @endforeach
            </x-ui.select>
            @if ($editable && $districts->isNotEmpty())
                <div class="ui-field">
                    <span class="ui-label" aria-hidden="true">&nbsp;</span>
                    <x-ui.button type="button" variant="secondary" icon="copy" wire:click="copyLastYear" loading="copyLastYear">Copy last year's values</x-ui.button>
                </div>
            @endif
        </div>
        @unless ($editable)
            <p class="cell-muted mt-2">You can view these targets. They are set by the regional office (the Regional Commercial Manager).</p>
        @endunless
    </x-ui.card>

    @if ($copiedFrom)
        <x-ui.alert tone="info" role="status" class="dash-row">The boxes were filled with the values of {{ $copiedFrom }}. Nothing is saved until you press Save targets.</x-ui.alert>
    @endif

    <form wire:submit="save">
        <x-ui.card :title="'Monthly targets for '.$year.($regionName ? ', '.$regionName : '')" :padded="false" class="dash-row">
            <div class="com-targets-wrap">
                <table class="com-targets" aria-label="Monthly targets by district for {{ $year }}">
                    <thead>
                        <tr>
                            <th scope="col" rowspan="2">District</th>
                            @foreach ($kpis as $field => $heading)
                                <th scope="colgroup" colspan="3" class="com-targets-kpi">{{ $heading }}</th>
                            @endforeach
                        </tr>
                        <tr>
                            @foreach ($kpis as $field => $heading)
                                <th scope="col" class="num">Private</th>
                                <th scope="col" class="num">Government (MDAs)</th>
                                <th scope="col" class="num">Total</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($districts as $district)
                            <tr wire:key="target-{{ $district->id }}-{{ $year }}">
                                <th scope="row">{{ $district->district_name }}</th>
                                @foreach ($kpis as $field => $heading)
                                    @foreach ($groups as $segment => $groupLabel)
                                        @php
                                            $key = 'rows.'.$district->id.'.'.$segment.'.'.$field;
                                            $inputId = 'target-'.$district->id.'-'.$segment.'-'.$field;
                                        @endphp
                                        <td class="num" data-label="{{ $short[$field] }}, {{ $groupLabel }}">
                                            @if ($editable)
                                                <input id="{{ $inputId }}" type="text" inputmode="decimal" autocomplete="off"
                                                    wire:model="{{ $key }}"
                                                    @if ($field === 'billing')
                                                        data-before="{{ $rows[$district->id][$segment]['billing'] ?? '' }}"
                                                        x-on:input="dirty = true; billingTyped('{{ $district->id }}', '{{ $segment }}', $el)"
                                                    @else
                                                        x-on:input="dirty = true"
                                                    @endif
                                                    @if ($field === 'collection') title="Filled from Billing as you type; change it if the collection target is different." @endif
                                                    @class(['form-input', 'ui-input', 'com-target-input', 'is-invalid' => $errors->has($key)])
                                                    aria-label="{{ $short[$field] }} target, {{ $groupLabel }}, {{ $district->district_name }} (a month)"
                                                    placeholder="No target"
                                                    @error($key) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @enderror>
                                                @error($key) <p class="ui-error" id="{{ $inputId }}-error" role="alert">{{ $message }}</p> @enderror
                                            @else
                                                {{ $saved[$district->id][$segment][$field] === null ? '-' : $show($field, $saved[$district->id][$segment][$field]) }}
                                            @endif
                                        </td>
                                    @endforeach
                                    @php $total = $totals[$district->id][$field]; @endphp
                                    <td class="num com-target-total" data-label="{{ $short[$field] }}, Total">
                                        @if ($editable)
                                            <span x-text="total($wire.rows['{{ $district->id }}'].private.{{ $field }}, $wire.rows['{{ $district->id }}'].mda.{{ $field }}, {{ $scale[$field] }}).monthly">{{ $total['monthly'] === null ? $missingText($total['missing']) : $show($field, $total['monthly']) }}</span>
                                            <small x-text="total($wire.rows['{{ $district->id }}'].private.{{ $field }}, $wire.rows['{{ $district->id }}'].mda.{{ $field }}, {{ $scale[$field] }}).year">{{ $total['year'] === null ? '' : 'Year (x12) '.$show($field, $total['year']) }}</small>
                                        @else
                                            <span>{{ $total['monthly'] === null ? $missingText($total['missing']) : $show($field, $total['monthly']) }}</span>
                                            @if ($total['year'] !== null) <small>Year (x12) {{ $show($field, $total['year']) }}</small> @endif
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="10" class="cell-muted">There are no districts here to show targets for.</td></tr>
                        @endforelse

                        @if ($districts->count() > 1)
                            <tr class="com-report-total">
                                <th scope="row">Region total</th>
                                @foreach ($kpis as $field => $heading)
                                    @foreach (['private', 'mda', 'all'] as $segment)
                                        @php $cell = $region[$field][$segment]; @endphp
                                        <td class="num @if ($segment === 'all') com-target-total @endif" data-label="{{ $short[$field] }}, {{ $segment === 'all' ? 'Total' : $groups[$segment] }}">
                                            @if ($cell['monthly'] === null)
                                                <span class="cell-muted">Not every district has one</span>
                                            @else
                                                <span>{{ $show($field, $cell['monthly']) }}</span>
                                                <small>Year (x12) {{ $show($field, $cell['year']) }}</small>
                                            @endif
                                        </td>
                                    @endforeach
                                @endforeach
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
            <div class="p-4 flex flex-wrap items-center justify-between gap-3">
                <div class="cell-muted">
                    <p>Collection is filled from Billing as you type (the targets are usually the same). Change it if the collection target is different: from then on it is left as you typed it.</p>
                    <p>Total = Private + Government (MDAs); it is worked out, never typed, and blank unless both are set. Others has no targets.</p>
                    <p>The region total is the sum of the districts and is shown only when every district has a target (saved values). A year without a target never borrows last year's.</p>
                </div>
                @if ($editable && $districts->isNotEmpty())
                    <div class="com-target-save">
                        <p class="cell-muted"><strong>Changing a target changes the efficiency of every month of this year</strong>, months already uploaded included.</p>
                        <x-ui.button type="submit" variant="primary" icon="check" loading="save">Save targets</x-ui.button>
                    </div>
                @endif
            </div>
        </x-ui.card>
    </form>
</div>
