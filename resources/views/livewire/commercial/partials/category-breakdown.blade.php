{{-- The category breakdown laid out like the company's "Revenue Summary Report By Category - With Grouping": PRIVATE, MDAs and
     OTHERS blocks (a row per category with customers), a total per block and the REPORT TOTAL. $breakdown is
     CommercialKpiService::breakdown()/district()['breakdown']; $scopeLabel names what it covers; nothing is worked out here. --}}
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
<x-ui.card :title="'By category'.(($scopeLabel ?? null) ? ', '.$scopeLabel : '')" :padded="false" class="dash-row">
    <x-ui.table :label="'Customers, volume, billing and collection by category'.(($scopeLabel ?? null) ? ', '.$scopeLabel : '')" :sticky="false" pin-first>
        <x-slot:head>
            <tr>
                <th scope="col">Category</th>
                <th scope="col" class="num">Customers</th>
                <th scope="col" class="num">Volume (m3)</th>
                <th scope="col" class="num">Billing (GH¢)</th>
                <th scope="col" class="num">Collection (GH¢)</th>
                <th scope="col" class="num">Collection ratio</th>
                <th scope="col" class="num">Owed (GH¢)</th>
                <th scope="col" class="num">Closing balance (GH¢)</th>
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
            <th scope="row">Report total (All)</th>
            @foreach ($cells($breakdown['total']) as $value)
                <td class="num">{{ $value }}</td>
            @endforeach
        </tr>
    </x-ui.table>
    <div class="p-4">
        <p class="cell-muted">Collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment); the collection ratio is collection / billing, "-" when nothing was billed. Owed adds up balances above zero only; the closing balance is the net Balance Due of the file (credits included).</p>
    </div>
</x-ui.card>
