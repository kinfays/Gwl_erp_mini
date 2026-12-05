@php
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas);
    $monthLabel = $context['month'] ? \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($context['month'])) : null;
    $sortHeader = function (string $column, string $label) use ($sort, $dir) {
        $arrow = $sort === $column ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';

        return '<button type="button" class="btn btn-ghost btn-sm" wire:click="sortBy(\''.$column.'\')" aria-label="Sort by '.e($label).'">'.e($label).$arrow.'</button>';
    };
    $meter = \App\Services\Commercial\Vocabulary::METER_STATUSES;
@endphp
<div>
    <x-ui.page-header title="Debtors and age of arrears" :description="'Who owes, how much and for how long'.($monthLabel ? ', at the end of '.$monthLabel : '').'.'">
        @if ($result && $canExport)
            <x-slot:actions>
                <x-ui.button :href="route('commercial.export', array_filter(['report' => 'debtors', 'format' => 'xlsx', 'month' => $context['month'], 'segment' => $segment, 'district' => $district, 'list' => $list, 'search' => $search, 'region' => $picksRegion ? $regionId : null]))" file="xlsx">Excel</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @include('livewire.commercial.partials.reach-notice')

    @if ($hasReach)
        @include('livewire.commercial.partials.toolbar')

        @if (! $result)
            <x-ui.empty-state icon="wallet" title="No month has been uploaded yet." />
        @else
            @if ($detail)
                <x-ui.card :title="$detail['account_no'].' - '.$detail['account_name']" class="dash-row">
                    <x-ui.table label="The account's uploaded months" :sticky="false" dense>
                        <x-slot:head>
                            <tr><th scope="col">Month</th><th scope="col">Route</th><th scope="col" class="num">Bill (GH¢)</th><th scope="col" class="num">Paid (GH¢)</th><th scope="col" class="num">Balance (GH¢)</th><th scope="col">Bill</th><th scope="col">Meter</th></tr>
                        </x-slot:head>
                        @foreach ($detail['months'] as $m)
                            <tr>
                                <th scope="row">{{ \App\Services\Commercial\Period::label(\App\Services\Commercial\Period::fromKey($m['month'])) }}</th>
                                <td>{{ ($districtNames[$detail['district_id']] ?? '') }} {{ $m['route_code'] }}</td>
                                <td class="num">{{ $money($m['bill']) }}</td>
                                <td class="num">{{ $money($m['paid']) }}</td>
                                <td class="num">{{ $money($m['balance']) }}</td>
                                <td>{{ $m['bill_status'] }}</td>
                                <td>{{ $meter[$m['meter_status']] ?? $m['meter_status'] }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                    <div class="mt-3"><x-ui.button size="sm" variant="ghost" wire:click="closeAccount">Close</x-ui.button></div>
                </x-ui.card>
            @endif

            @if ($summary && $summary['total'])
                @php $t = $summary['total']; @endphp
                <div class="ui-stat-grid dash-row">
                    <x-ui.stat-tile label="Total Arrears (GH¢)" :value="$money($t['owed'])" icon="wallet" tone="danger" :meta="number_format($t['owing']).' accounts in arrears'" />
                    <x-ui.stat-tile label="Average time since last payment" :value="$t['avg_days'] === null ? '-' : number_format($t['avg_days']).' days'" icon="clock" meta="Weighted by what each customer owes" />
                    <x-ui.stat-tile label="Months of bills owed" :value="$t['avg_months_owed'] === null ? '-' : number_format($t['avg_months_owed'], 1)" icon="file-text" meta="Balance owed / latest monthly bill, weighted" />
                    <x-ui.stat-tile label="Customers in credit (GH¢)" :value="$money($t['credit'])" icon="circle-check" tone="success" meta="Kept apart, never netted off" />
                </div>

                <x-ui.card title="Total Arrears by age of the last payment" :padded="false" class="dash-row">
                    <x-ui.table label="Total Arrears by age band and district" :sticky="false">
                        <x-slot:head>
                            <tr>
                                <th scope="col">District</th>
                                @foreach ($bands as $label) <th scope="col" class="num">{{ $label }}</th> @endforeach
                                <th scope="col" class="num">Total Arrears (GH¢) @include('livewire.commercial.partials.info-tip', ['text' => \App\Services\Commercial\Vocabulary::TOTAL_ARREARS_INFO])</th>
                                <th scope="col" class="num">Average days</th>
                                <th scope="col" class="num">Months of bills owed</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($summary['districts'], count($summary['districts']) > 1 ? [$t] : []) as $row)
                            <tr @class(['font-semibold' => $row['district_id'] === 0])>
                                <th scope="row">{{ $row['name'] }}</th>
                                @foreach (array_keys($bands) as $band) <td class="num">{{ $money($row['bands'][$band]) }}<div class="cell-muted">{{ number_format($row['band_accounts'][$band]) }}</div></td> @endforeach
                                <td class="num">{{ $money($row['owed']) }}</td>
                                <td class="num">{{ $row['avg_days'] === null ? '-' : number_format($row['avg_days']) }}</td>
                                <td class="num">{{ $row['avg_months_owed'] === null ? '-' : number_format($row['avg_months_owed'], 1) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>
            @endif

            @if ($categorySummary && $categorySummary['total'])
                @php $ct = $categorySummary['total']; @endphp
                <x-ui.card title="Government (MDAs): who owes, by category" :padded="false" class="dash-row">
                    <div class="p-4">
                        <p>
                            <strong>{{ number_format($ct['no_payment_90']) }}</strong> MDA {{ $ct['no_payment_90'] === 1 ? 'account is' : 'accounts are' }} in arrears with no payment in the last 90 days (GH¢ {{ $money($ct['no_payment_90_owed']) }} of GH¢ {{ $money($ct['owed']) }} Total Arrears).
                            <button type="button" class="link" wire:click="$set('list', 'top20')">See the top 20 debtors</button>
                            or <a class="link" href="{{ route('commercial.trends', ['month' => $context['month'], 'segment' => 'mda']) }}">the MDAs' collection ratio month by month</a>.
                        </p>
                    </div>
                    <x-ui.table label="MDAs owed amount and age of arrears by category" :sticky="false">
                        <x-slot:head>
                            <tr>
                                <th scope="col">Category</th>
                                <th scope="col" class="num">Accounts in arrears</th>
                                <th scope="col" class="num">Total Arrears (GH¢)</th>
                                <th scope="col" class="num">No payment in 90 days</th>
                                <th scope="col" class="num">Average days since payment</th>
                                <th scope="col" class="num">Months of bills owed</th>
                            </tr>
                        </x-slot:head>
                        @foreach (array_merge($categorySummary['districts'], [$ct + ['code' => 'total']]) as $row)
                            <tr wire:key="mda-cat-{{ $row['code'] ?? 'total' }}" @class(['font-semibold' => ($row['code'] ?? '') === 'total'])>
                                <th scope="row">{{ $row['name'] === 'Total' ? 'MDAs total' : $row['name'] }}</th>
                                <td class="num">{{ number_format($row['owing']) }}</td>
                                <td class="num">{{ $money($row['owed']) }}</td>
                                <td class="num">{{ number_format($row['no_payment_90']) }}<div class="cell-muted">GH¢ {{ $money($row['no_payment_90_owed']) }}</div></td>
                                <td class="num">{{ $row['avg_days'] === null ? '-' : number_format($row['avg_days']) }}</td>
                                <td class="num">{{ $row['avg_months_owed'] === null ? '-' : number_format($row['avg_months_owed'], 1) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>
            @endif

            <x-ui.card :title="$lists[$list]" :padded="false" class="dash-row">
                <div class="p-4 com-toolbar">
                    @if ($districtChoices->count() > 1)
                        <x-ui.select label="District" wire:model.live="district">
                            <option value="">Every district</option>
                            @foreach ($districtChoices as $choice)
                                <option value="{{ $choice->id }}">{{ $choice->district_name }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif
                    <x-ui.select label="List" wire:model.live="list">
                        @foreach ($lists as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input label="Find a customer" wire:model.live.debounce.400ms="search" placeholder="Account number or name" icon="search" />
                </div>
                <x-ui.table :label="$lists[$list].', '.$monthLabel" pin-first>
                    <x-slot:head>
                        <tr>
                            <th scope="col">{!! $sortHeader('account_no', 'Account') !!}</th>
                            <th scope="col">{!! $sortHeader('account_name', 'Name') !!}</th>
                            <th scope="col">{!! $sortHeader('route_code', 'Route') !!}</th>
                            <th scope="col">Category</th>
                            <th scope="col">Status</th>
                            <th scope="col">Meter</th>
                            <th scope="col" class="num">{!! $sortHeader('balance_due', 'Owed (GH¢)') !!}</th>
                            <th scope="col" class="num">{!! $sortHeader('month_total', 'Last bill (GH¢)') !!}</th>
                            <th scope="col" class="num">Months of bills owed</th>
                            <th scope="col">{!! $sortHeader('last_pay_date', 'Last payment') !!}</th>
                            <th scope="col" class="num">Days since</th>
                            <th scope="col">Age</th>
                            <th scope="col" class="num">Months in arrears</th>
                        </tr>
                    </x-slot:head>
                    @forelse ($result['rows'] as $row)
                        @php $run = $row['months_in_arrears']; @endphp
                        <tr wire:key="debtor-{{ $row['id'] }}">
                            <th scope="row"><button type="button" class="link" wire:click="showAccount('{{ $row['account_no'] }}')">{{ $row['account_no'] }}</button></th>
                            <td>{{ $row['account_name'] }}</td>
                            <td class="nowrap">{{ $districtNames[$row['district_id']] ?? '' }} {{ $row['route_code'] }}</td>
                            <td>{{ $row['category_label'] }}</td>
                            <td>{{ $row['status_label'] }}</td>
                            <td>{{ $meter[$row['meter_status']] ?? $row['meter_status'] }}</td>
                            <td class="num">{{ $money($row['balance']) }}</td>
                            <td class="num">{{ $money($row['last_bill']) }}</td>
                            <td class="num">{{ $row['months_owed'] === null ? '-' : number_format($row['months_owed'], 1) }}</td>
                            <td>{{ $row['last_pay_date'] ? \Illuminate\Support\Carbon::parse($row['last_pay_date'])->format('d M Y') : 'Never' }}</td>
                            <td class="num">{{ $row['days'] ?? '-' }}</td>
                            <td>{{ $bands[$row['band']] }}</td>
                            <td class="num">{{ $run['needs_history'] ? 'Needs more months' : ($run['at_least'] ? $run['months'].' or more' : $run['months']) }}</td>
                        </tr>
                    @empty
                        @if ($result['needs_months'])
                            <x-ui.empty-row :colspan="13" icon="clock" title="Needs more uploaded months." />
                        @else
                            <x-ui.empty-row :colspan="13" icon="search" title="Nobody in this list." />
                        @endif
                    @endforelse
                </x-ui.table>
                @if ($list !== 'top20')
                    <div class="p-4">{{ $result['page']->links() }}</div>
                @endif
            </x-ui.card>

            <x-ui.card title="How these figures are worked out" class="dash-row">
                <ul class="list-disc pl-5 cell-muted">
                    <li><strong>Total Arrears</strong> adds up the balances above zero. A customer in credit (a negative balance) is shown apart and never taken off what others owe, so Total Arrears can be higher than the closing balance. In the list, <strong>Owed</strong> is one account's balance owed.</li>
                    <li><strong>Days since last payment</strong> are counted to the end of {{ $monthLabel }}. A customer with no payment date has "never" paid.</li>
                    <li><strong>Months of bills owed</strong> = what the customer owes / their latest monthly bill (blank if never billed).</li>
                    <li><strong>Months in arrears</strong> = how many uploaded months in a row, up to this one, the balance has been above zero. It needs earlier months; "or more" means it goes back to the first uploaded month.</li>
                    <li>A district's average days and months of bills owed are weighted by what each customer owes.</li>
                    <li><strong>Stopped paying</strong>: paid something in the previous uploaded month and nothing this month.</li>
                </ul>
            </x-ui.card>
        @endif
    @endif
</div>
