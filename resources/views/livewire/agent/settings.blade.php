{{-- Assistant settings (docs/24-agent-platform.md): the master switch and one row per registered module. --}}
@php
    $when = fn ($row) => $row['changed_at'] ? $row['changed_at']->format('j M Y, H:i').' by '.($row['changed_by'] ?? 'unknown').($row['reason'] ? ' ("'.$row['reason'].'")' : '') : 'Never changed';
@endphp
<div>
    <x-ui.page-header title="Assistant settings" description="Switch the read-only assistants on or off for everyone. A switch takes effect at once, also for answers already being worked out." />

    @if (session('status'))
        <x-ui.alert tone="success" role="status">{{ session('status') }}</x-ui.alert>
    @endif

    <x-ui.card title="Master switch" description="Turning the master switch off stops every module's assistant." class="dash-row">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p><strong>{{ $status['global']['enabled'] ? 'On' : 'Off' }}</strong>@unless ($status['global']['deployed']) <span class="cell-muted">(the server's GWL_AGENT_ENABLED flag is off, so no assistant runs)</span>@endunless</p>
                <p class="cell-muted">{{ $when($status['global']) }}</p>
            </div>
            <div class="flex items-end gap-2">
                <x-ui.input label="Reason (optional)" wire:model="reasons.global" maxlength="255" />
                @if ($status['global']['enabled'])
                    <x-ui.button variant="danger" wire:click="turn('global', false)" wire:confirm="Turn the master switch off? This stops every module's assistant at once.">Turn off</x-ui.button>
                @else
                    <x-ui.button variant="primary" wire:click="turn('global', true)" wire:confirm="Turn the master switch on? Each module's assistant still needs its own switch.">Turn on</x-ui.button>
                @endif
            </div>
        </div>
    </x-ui.card>

    <x-ui.card title="Modules" :padded="false" class="dash-row">
        <x-ui.table>
            <x-slot:head>
                <tr><th>Module</th><th>Switch</th><th>Server flags</th><th>What it sends to the model</th><th>Last change</th><th class="text-right">Action</th></tr>
            </x-slot:head>
                @foreach ($status['modules'] as $row)
                    <tr wire:key="agent-{{ $row['slug'] }}">
                        <td>{{ $row['label'] }}</td>
                        <td>{{ $row['enabled'] ? 'On' : 'Off' }}</td>
                        <td>
                            @foreach ($row['deploy_flags'] as $flag => $value)
                                <div class="cell-muted">{{ $flag }}: {{ $value ? 'on' : 'off' }}</div>
                            @endforeach
                        </td>
                        <td>
                            <ul class="list-disc pl-4">
                                @foreach ($row['data_categories'] as $category)
                                    <li>{{ $category }}</li>
                                @endforeach
                            </ul>
                        </td>
                        <td class="cell-muted">{{ $when($row) }}</td>
                        <td class="text-right">
                            <div class="flex items-end justify-end gap-2">
                                <x-ui.input label="Reason (optional)" wire:model="reasons.{{ $row['slug'] }}" maxlength="255" />
                                @if ($row['enabled'])
                                    <x-ui.button variant="danger" wire:click="turn('{{ $row['slug'] }}', false)" wire:confirm="Turn the {{ $row['label'] }} assistant off?">Turn off</x-ui.button>
                                @else
                                    <x-ui.button variant="primary" wire:click="turn('{{ $row['slug'] }}', true)" wire:confirm="Turn the {{ $row['label'] }} assistant on?">Turn on</x-ui.button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
        </x-ui.table>
    </x-ui.card>
</div>
