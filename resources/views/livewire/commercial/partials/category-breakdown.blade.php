{{-- The category breakdown laid out like the company's "Revenue Summary Report By Category - With Grouping": the PRIVATE and
     MDAs blocks (the counted groups; a row per category with customers), a total per block and the total (Private + Government).
     $breakdown is CommercialKpiService::breakdown()/district()['breakdown']; $scopeLabel names what it covers. Optional:
     $districtChoices (the District select, only for people who read a whole region; wire:model `district`) and $exportParams
     (the Excel / PDF buttons). Nothing is worked out here. --}}
@php
    $fmt = \App\Services\Commercial\Format::class;
    $ratio = fn ($value) => $value === null ? '-' : number_format($value * 100, 2).'%';
    $cells = function (array $c) use ($fmt, $ratio) {
        return [
            number_format($c['accounts']),
            $fmt::cell('sales', $c['sales']),
            $fmt::cell('billing', $c['billing']),
            $fmt::cell('collection', $c['collection']),
            $ratio($c['collection_ratio']),
            $fmt::cell('billing', $c['owed']),
            $fmt::cell('billing', $c['closing']),
        ];
    };
@endphp
<x-ui.card title="By category" :description="$scopeLabel ?? null" :padded="false" class="dash-row" wire:key="breakdown-card">
    @if (! empty($districtChoices) || ! empty($exportParams))
        <x-slot:actions>
            @if (! empty($districtChoices))
                <x-ui.select label="District" id="breakdown-district" wire:model.live="district">
                    <option value="">All districts</option>
                    @foreach ($districtChoices as $choice)
                        <option value="{{ $choice->id }}">{{ $choice->district_name }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            @if (! empty($exportParams))
                <x-ui.button :href="route('commercial.export', $exportParams + ['format' => 'xlsx'])" file="xlsx">Excel</x-ui.button>
                <x-ui.button :href="route('commercial.export', $exportParams + ['format' => 'pdf'])" file="pdf">PDF</x-ui.button>
            @endif
        </x-slot:actions>
    @endif
    <x-ui.table :label="'Customers, sales, billing and collection by category'.(($scopeLabel ?? null) ? ', '.$scopeLabel : '')" :sticky="false" pin-first>
        <x-slot:head>
            <tr>
                <th scope="col">Category</th>
                <th scope="col" class="num">Customers</th>
                <th scope="col" class="num">Sales (m3)</th>
                <th scope="col" class="num">Billing (GH¢)</th>
                <th scope="col" class="num">Collection (GH¢)</th>
                <th scope="col" class="num">Collection ratio</th>
                <th scope="col" class="num">Total Arrears (GH¢) @include('livewire.commercial.partials.info-tip', ['text' => \App\Services\Commercial\Vocabulary::TOTAL_ARREARS_INFO])</th>
                <th scope="col" class="num">Closing balance (GH¢) @include('livewire.commercial.partials.info-tip', ['text' => \App\Services\Commercial\Vocabulary::CLOSING_BALANCE_INFO])</th>
            </tr>
        </x-slot:head>
        @foreach ($breakdown['blocks'] as $block)
            <tr class="com-block-head" wire:key="block-{{ $block['segment'] }}">
                <th scope="rowgroup" colspan="8">{{ $block['label'] }}</th>
            </tr>
            @forelse ($block['rows'] as $row)
                <tr wire:key="cat-{{ $block['segment'] }}-{{ $row['code'] }}">
                    <th scope="row">{{ $row['label'] }}@if (! $row['mapped']) <x-ui.badge tone="warning">not in a group</x-ui.badge>@endif</th>
                    @foreach ($cells($row) as $value)
                        <td class="num">{{ $value }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="8" class="cell-muted">No {{ $block['label'] }} customers this month.</td></tr>
            @endforelse
            <tr class="com-block-total">
                <th scope="row">{{ $block['label'] }} total</th>
                @foreach ($cells($block['total']) as $value)
                    <td class="num">{{ $value }}</td>
                @endforeach
            </tr>
        @endforeach
        <tr class="com-report-total">
            <th scope="row">Total (Private + Government)</th>
            @foreach ($cells($breakdown['total']) as $value)
                <td class="num">{{ $value }}</td>
            @endforeach
        </tr>
    </x-ui.table>
    <div class="p-4">
        <p class="cell-muted">Collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment); the collection ratio is collection / billing, "-" when nothing was billed. Total Arrears adds up balances above zero only (credits are not netted off, so it can be higher than the closing balance); the closing balance is the net Balance Due of the file (credits included).</p>
    </div>
</x-ui.card>
