@php
    $money = fn ($pesewas) => \App\Services\Commercial\Money::format($pesewas === null ? null : (int) $pesewas);
    $volume = fn ($m3) => \App\Services\Commercial\Volume::format($m3);
    $label = fn ($month) => $month ? \App\Services\Commercial\Period::label($month) : 'Not read yet';
    $tone = fn ($status) => match ($status) {
        \App\Models\ComUpload::LIVE => 'success',
        \App\Models\ComUpload::PENDING => 'warning',
        \App\Models\ComUpload::FAILED => 'danger',
        \App\Models\ComUpload::QUEUED, \App\Models\ComUpload::PROCESSING => 'primary',
        default => 'neutral',
    };
@endphp
<div>
    <x-ui.page-header title="Uploads" description="Upload the billing system's Detailed Billing Report, one month per file. It is read and checked first; nothing changes on the other pages until you publish it." />

    @if ($flash)
        <x-ui.alert tone="success" role="status" class="dash-row">{{ $flash }}</x-ui.alert>
    @endif

    <x-ui.card title="Upload a month" class="dash-row">
        <form method="POST" action="{{ route('commercial.uploads.store') }}" enctype="multipart/form-data" class="ui-form-grid">
            @csrf
            @if ($writableRegions->isNotEmpty())
                <x-ui.select label="Region" name="region" :error="false" required>
                    <option value="">Choose the region...</option>
                    @foreach ($writableRegions as $region)
                        <option value="{{ $region->id }}" @selected(old('region') == $region->id)>{{ $region->region_name }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            <div class="ui-field">
                <label class="ui-label" for="commercial-file">Detailed Billing Report (.xlsx, at most {{ $maxMb }} MB)</label>
                <input id="commercial-file" type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="form-input ui-input" required>
                <p class="ui-hint">Export it from the billing system for ONE month and your region, and upload it as it is (do not edit it). A large month takes a few minutes to read.</p>
            </div>
            <div class="span-2">
                <x-ui.button type="submit" variant="primary" icon="upload">Upload and check</x-ui.button>
            </div>
            @if ($formErrors && $formErrors->any())
                <div class="span-2">
                    @foreach ($formErrors->all() as $message)
                        <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert>
                    @endforeach
                </div>
            @endif
        </form>
    </x-ui.card>

    @if ($selectedUpload)
        <x-ui.card :title="'Upload #'.$selectedUpload->id.' - '.$label($selectedUpload->period_month).' - '.$selectedUpload->region?->region_name" class="dash-row">
            <div @if ($selectedUpload->isWorking()) wire:poll.2s @endif>
                <p>
                    <x-ui.badge :tone="$tone($selectedUpload->status)">{{ $selectedUpload->statusLabel() }}</x-ui.badge>
                    <span class="cell-muted">{{ $selectedUpload->progress_note }}</span>
                </p>

                @if ($selectedUpload->isWorking())
                    <p class="cell-muted" aria-live="polite">{{ number_format($selectedUpload->rows_read) }} rows read. You may leave this page; the reading carries on.</p>
                @endif

                @error('actions.publish') <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert> @enderror
                @error('actions.discard') <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert> @enderror

                @if (! $selectedUpload->isWorking() && $selectedUpload->status !== \App\Models\ComUpload::FAILED)
                    @php
                        $checks = $selectedUpload->checks ?? ['blockers' => [], 'warnings' => []];
                        $preview = $selectedUpload->preview ?? ['districts' => [], 'totals' => []];
                    @endphp

                    <div class="dash-row">
                        <strong>{{ number_format($selectedUpload->customer_count) }}</strong> customers,
                        <strong>{{ number_format($selectedUpload->route_count) }}</strong> routes,
                        <strong>{{ number_format($selectedUpload->district_count) }}</strong> districts read from {{ number_format($selectedUpload->rows_read) }} rows.
                    </div>

                    @if ($selectedUpload->blocker_count > 0)
                        <x-ui.alert tone="danger" role="alert" :title="number_format($selectedUpload->blocker_count).' '.\Illuminate\Support\Str::plural('problem', $selectedUpload->blocker_count).' to fix before this file can be published'">
                            Nothing from this file has been stored. Fix the report in the billing system (or ask ICT about a district name) and upload it again.
                        </x-ui.alert>
                        <x-ui.table label="Problems found in the file" :sticky="false" dense>
                            <x-slot:head>
                                <tr><th scope="col">Route</th><th scope="col">Field</th><th scope="col" class="num">Row</th><th scope="col" class="num">In the file</th><th scope="col" class="num">Worked out</th><th scope="col">What is wrong</th></tr>
                            </x-slot:head>
                            @foreach ($checks['blockers'] as $problem)
                                <tr>
                                    <td>{{ $problem['route'] ?? '' }}</td>
                                    <td>{{ $problem['field'] ?? '' }}</td>
                                    <td class="num">{{ $problem['row'] ?? '' }}</td>
                                    <td class="num">{{ $problem['expected'] ?? '' }}</td>
                                    <td class="num">{{ $problem['found'] ?? '' }}</td>
                                    <td>{{ $problem['message'] }}</td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                        @if ($selectedUpload->blocker_count > count($checks['blockers']))
                            <p class="cell-muted">Only the first {{ count($checks['blockers']) }} problems are listed.</p>
                        @endif
                    @else
                        <x-ui.alert tone="success" role="status">Every route adds up: the customer count and the totals of each route equal the sum of its rows, and every Month Total equals its charges.</x-ui.alert>
                    @endif

                    @if (! empty($checks['warnings']))
                        <x-ui.alert tone="warning" role="status" title="Worth knowing">
                            <ul class="list-disc pl-5">
                                @foreach ($checks['warnings'] as $warning)
                                    <li>{{ $warning }}</li>
                                @endforeach
                            </ul>
                        </x-ui.alert>
                    @endif

                    @if (! empty($preview['districts']))
                        @php
                            // A preview read before the groups (private_* keys only) still shows its Private figures.
                            $group = fn (array $row, string $segment, string $key) => $row['segments'][$segment][$key] ?? ($segment === 'private' ? ($row['private_'.$key] ?? null) : null);
                            $cell = fn ($value, string $key) => $value === null ? '-' : ($key === 'volume' ? $volume($value) : ($key === 'accounts' ? number_format($value) : $money($value)));
                            $columns = [['private', 'accounts', 'Private customers'], ['private', 'volume', 'Private sales (m3)'], ['private', 'billing', 'Private billing (GH¢)'], ['private', 'collection', 'Private collection (GH¢)'], ['mda', 'accounts', 'MDA customers'], ['mda', 'billing', 'MDA billing (GH¢)'], ['mda', 'collection', 'MDA collection (GH¢)'], ['others', 'accounts', 'Other customers'], ['others', 'collection', 'Other collection (GH¢)']];
                        @endphp
                        <x-ui.table label="Preview of the month by district" :sticky="false" class="dash-row">
                            <x-slot:head>
                                <tr>
                                    <th scope="col">District</th>
                                    <th scope="col" class="num">Routes</th>
                                    <th scope="col" class="num">Customers</th>
                                    @foreach ($columns as [$segmentKey, $key, $heading])
                                        <th scope="col" class="num">{{ $heading }}</th>
                                    @endforeach
                                    <th scope="col" class="num">All billing (GH¢)</th>
                                    <th scope="col" class="num">All collection (GH¢)</th>
                                </tr>
                            </x-slot:head>
                            @foreach (array_merge($preview['districts'], [['name' => 'Whole file', 'district_id' => -1, 'is_total' => true] + $preview['totals']]) as $row)
                                <tr @class(['font-semibold' => $row['is_total'] ?? false])>
                                    <th scope="row">{{ $row['name'] }} @if (! $row['district_id']) <x-ui.badge tone="danger">not matched</x-ui.badge> @endif</th>
                                    <td class="num">{{ number_format($row['routes']) }}</td>
                                    <td class="num">{{ number_format($row['accounts']) }}</td>
                                    @foreach ($columns as [$segmentKey, $key, $heading])
                                        <td class="num">{{ $cell($group($row, $segmentKey, $key), $key) }}</td>
                                    @endforeach
                                    <td class="num">{{ $money($row['billing']) }}</td>
                                    <td class="num">{{ $money($row['collection']) }}</td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                        <p class="cell-muted dash-row">Groups are those of the company's Revenue Summary Report By Category (Commercial > the "What is in ...?" note). Collection is Total Payments: Paid This Month + Prev Month Payment + Offset Payment.</p>
                        @if (! empty($preview['unmapped']))
                            <x-ui.alert tone="info" role="status" class="dash-row">
                                Not in a category group, counted under Others as Unknown:
                                {{ implode(', ', array_map(fn ($u) => ($u['code'] === '' ? 'blank' : $u['code']).' ('.number_format($u['accounts']).' '.\Illuminate\Support\Str::plural('customer', $u['accounts']).')', $preview['unmapped'])) }}.
                            </x-ui.alert>
                        @endif
                    @endif

                    <div class="flex flex-wrap gap-3 dash-row">
                        @if ($selectedUpload->canBePublished())
                            @if ($liveSameMonth)
                                <x-ui.alert tone="warning" role="status">{{ $label($selectedUpload->period_month) }} is already live (upload #{{ $liveSameMonth->id }}). Publishing replaces it: its figures are kept as history, its customer list is removed.</x-ui.alert>
                            @endif
                            <x-ui.button variant="primary" icon="check" wire:click="publish({{ $selectedUpload->id }})" wire:confirm="Publish {{ $label($selectedUpload->period_month) }}? Every Commercial page will show these figures." loading="publish">Publish {{ $label($selectedUpload->period_month) }}</x-ui.button>
                        @endif
                        @if ($selectedUpload->isPending())
                            <x-ui.button variant="ghost" icon="trash-2" wire:click="discard({{ $selectedUpload->id }})" wire:confirm="Discard this upload? Nothing from it will be kept." loading="discard">Discard</x-ui.button>
                        @endif
                    </div>
                @endif
            </div>
        </x-ui.card>
    @endif

    <x-ui.card title="History" :padded="false" class="dash-row">
        <x-ui.table label="Uploads, newest first" :sticky="false">
            <x-slot:head>
                <tr>
                    <th scope="col">Month</th>
                    @if ($writableRegions->isNotEmpty()) <th scope="col">Region</th> @endif
                    <th scope="col">Status</th>
                    <th scope="col" class="num">Customers</th>
                    <th scope="col" class="num">Routes</th>
                    <th scope="col">Uploaded</th>
                    <th scope="col">Published</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </x-slot:head>
            @forelse ($history as $upload)
                <tr wire:key="upload-{{ $upload->id }}">
                    <th scope="row">{{ $label($upload->period_month) }}</th>
                    @if ($writableRegions->isNotEmpty()) <td>{{ $upload->region?->region_name }}</td> @endif
                    <td>
                        <x-ui.badge :tone="$tone($upload->status)">{{ $upload->statusLabel() }}</x-ui.badge>
                        @if ($upload->status === \App\Models\ComUpload::VOIDED && $upload->void_reason !== \App\Models\ComUpload::REPLACED_REASON)
                            <div class="cell-muted">Withdrawn: {{ $upload->void_reason }}</div>
                        @endif
                    </td>
                    <td class="num">{{ number_format($upload->customer_count) }}</td>
                    <td class="num">{{ number_format($upload->route_count) }}</td>
                    <td>{{ $upload->uploader?->full_name ?? 'Unknown' }}<div class="cell-muted">{{ $upload->created_at?->format('d M Y, H:i') }}</div></td>
                    <td>@if ($upload->published_at) {{ $upload->publisher?->full_name ?? 'Unknown' }}<div class="cell-muted">{{ $upload->published_at->format('d M Y, H:i') }}</div> @else <span class="cell-muted">Not published</span> @endif</td>
                    <td class="nowrap">
                        <x-ui.button size="sm" variant="ghost" icon="eye" wire:click="show({{ $upload->id }})">View</x-ui.button>
                        @if ($upload->isLive())
                            <x-ui.button size="sm" variant="ghost" wire:click="startWithdraw({{ $upload->id }})">Withdraw</x-ui.button>
                        @endif
                    </td>
                </tr>
                @if ($withdrawingId === $upload->id)
                    <tr wire:key="withdraw-{{ $upload->id }}">
                        <td colspan="8">
                            <form wire:submit="withdraw" class="ui-form-grid">
                                <x-ui.textarea label="Why is this month withdrawn?" wire:model="withdrawReason" error="withdraw.reason" rows="2" />
                                <div class="flex gap-3 items-end">
                                    <x-ui.button type="submit" variant="danger" loading="withdraw">Withdraw {{ $label($upload->period_month) }}</x-ui.button>
                                    <x-ui.button variant="ghost" wire:click="cancelWithdraw">Cancel</x-ui.button>
                                </div>
                            </form>
                        </td>
                    </tr>
                @endif
            @empty
                <x-ui.empty-row :colspan="8" icon="upload" title="No uploads yet." />
            @endforelse
        </x-ui.table>
    </x-ui.card>
</div>
