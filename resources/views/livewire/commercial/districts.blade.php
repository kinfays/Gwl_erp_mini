@php
    $fmt = \App\Services\Commercial\Format::class;
    $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
    $targets = $overview['has_targets'] ?? false;
    $columns = 2 + ($targets ? 9 : 3) + 1;
@endphp
<div>
    <x-ui.page-header title="Districts" :description="'Every district'.($context['region_name'] ? ' of '.$context['region_name'] : '').($monthLabel ? ' for '.$monthLabel : '').'.'" />

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar')

        @if (! $overview)
            <x-ui.empty-state icon="upload" title="No month has been uploaded yet." />
        @else
            <x-ui.card :title="$monthLabel" :padded="false" class="dash-row">
                <x-ui.table :label="'Sales, billing and collection by district, '.$monthLabel" pin-first>
                    <x-slot:head>
                        <tr>
                            <th scope="col">District</th>
                            <th scope="col" class="num">Customers</th>
                            @foreach (['sales' => 'Sales (m3)', 'billing' => 'Billing (GH¢)', 'collection' => 'Collection (GH¢)'] as $key => $heading)
                                <th scope="col" class="num">{{ $heading }}</th>
                                @if ($targets)
                                    <th scope="col" class="num">Target a month</th>
                                    <th scope="col" class="num">Efficiency</th>
                                @endif
                            @endforeach
                            <th scope="col" class="num">Collected per GH¢ 100 billed</th>
                        </tr>
                    </x-slot:head>

                    @foreach (array_merge($overview['districts'], [$overview['total'] + ['is_total' => true]]) as $row)
                        @php $isTotal = $row['is_total'] ?? false; @endphp
                        <tr wire:key="district-{{ $isTotal ? 'total' : $row['district_id'] }}" @class(['font-semibold' => $isTotal])>
                            <th scope="row">
                                @if ($isTotal)
                                    {{ count($overview['districts']) > 1 ? 'Region total' : 'Total' }}
                                @else
                                    <a class="link" href="{{ route('commercial.district', ['district' => $row['district_id'], 'month' => $context['month'], 'segment' => $segment]) }}">{{ $row['name'] }}</a>
                                @endif
                            </th>
                            @if (! $row['has_figures'])
                                <td class="cell-muted" colspan="{{ $columns - 1 }}">No figures this month</td>
                            @else
                                <td class="num">{{ number_format($row['figures']['accounts']) }}</td>
                                @foreach (['sales', 'billing', 'collection'] as $key)
                                    @php $values = $row['kpis'][$key]; @endphp
                                    <td class="num">{{ $fmt::cell($key, $values['actual']) }}</td>
                                    @if ($targets)
                                        <td class="num">{{ $values['target'] === null ? ($isTotal ? 'Not every district has one' : 'No target') : $fmt::cell($key, $values['target']) }}</td>
                                        <td class="num"><span class="com-tone-{{ $values['tone'] ?? 'none' }}">{{ $fmt::percent($values['efficiency']) }}</span></td>
                                    @endif
                                @endforeach
                                <td class="num">{{ $row['collection_ratio'] === null ? '-' : number_format($row['collection_ratio'] * 100, 0) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </x-ui.table>
                <div class="p-4">
                    <p class="cell-muted">
                        @if ($targets)
                            The monthly target is the yearly target divided by 12. The region target is the sum of its districts' and is shown only when every district with figures this year has one.
                        @else
                            Targets and efficiency are for Private customers only.
                        @endif
                        "Collected per GH¢ 100 billed" is the collection ratio: above 100 means more money came in than was billed this month (old debts paid).
                    </p>
                </div>
            </x-ui.card>
        @endif
    @endif
</div>
