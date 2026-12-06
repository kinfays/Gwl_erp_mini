{{-- The assistant of one module (docs/24-agent-platform.md). Answers are shown as plain text: never as HTML or links. --}}
<div @if ($working) wire:poll.2s @endif>
    <x-ui.page-header :title="$label.' assistant'" description="Ask about the figures you can already see in this module. The assistant only reads: it never changes, approves or sends anything, and it never sees a customer's name, account or meter number.">
        <x-slot:actions>
            <x-ui.button wire:click="newConversation" icon="plus">New conversation</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @unless ($on)
        <x-ui.alert tone="warning" role="status">{{ $offNotice }}</x-ui.alert>
    @endunless

    <div class="grid gap-4 lg:grid-cols-4 dash-row">
        <x-ui.card title="Your conversations" class="lg:col-span-1">
            @if ($conversations->isEmpty())
                <p class="cell-muted">No conversations yet.</p>
            @else
                <ul class="space-y-2">
                    @foreach ($conversations as $item)
                        <li class="flex items-center justify-between gap-2">
                            <button type="button" wire:click="openConversation({{ $item->id }})" class="btn btn-ghost btn-sm {{ $conversation?->id === $item->id ? 'is-active' : '' }}">
                                {{ ($item->last_message_at ?? $item->created_at)?->format('j M Y, H:i') }}
                            </button>
                            <button type="button" wire:click="deleteConversation({{ $item->id }})" wire:confirm="Delete this conversation? This cannot be undone." class="btn btn-ghost btn-sm btn-icon" title="Delete" aria-label="Delete this conversation">
                                <x-ui.icon name="trash-2" />
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="cell-muted mt-3">Conversations are deleted after {{ $retentionDays }} days.</p>
        </x-ui.card>

        <div class="lg:col-span-3 space-y-4">
            <x-ui.card>
                @if ($messages->isEmpty())
                    <x-ui.empty-state icon="sparkles" title="Ask a question about your figures." :description="$on ? 'For example:' : null">
                        @foreach ($suggestions as $i => $suggestion)
                            <x-ui.button size="sm" wire:click="useSuggestion({{ $i }})">{{ $suggestion }}</x-ui.button>
                        @endforeach
                    </x-ui.empty-state>
                @else
                    <ol class="space-y-4" aria-live="polite">
                        @foreach ($messages as $message)
                            <li class="{{ $message->role === 'user' ? 'agent-msg agent-msg-user' : 'agent-msg agent-msg-assistant' }}">
                                <p class="ui-label">{{ $message->role === 'user' ? 'You' : 'Assistant' }}</p>
                                <div class="agent-msg-body">{!! nl2br(e($message->body)) !!}</div>

                                @foreach ($files->get($message->id, []) as $file)
                                    {{-- A report the assistant prepared: outline only; the file is made when the owner asks. --}}
                                    <div class="agent-file mt-3 rounded-lg border p-3" wire:key="agent-file-{{ $file->id }}">
                                        <p class="font-semibold">{{ $file->preview['title'] ?? 'Report' }} <x-ui.badge>{{ strtoupper($file->format) }}</x-ui.badge></p>
                                        <ul class="mt-1 text-sm">
                                            @foreach ($file->preview['outline'] ?? [] as $section)
                                                <li>
                                                    <strong>{{ $section['heading'] }}</strong>:
                                                    {{ collect($section['blocks'])->map(fn ($b) => $b['kind'] === 'text' ? 'text' : $b['title'].' ('.number_format($b['rows']).' rows)')->implode('; ') }}
                                                </li>
                                            @endforeach
                                        </ul>
                                        @if (! empty($file->preview['warnings']))
                                            <x-ui.alert tone="warning" class="mt-2">
                                                @foreach ($file->preview['warnings'] as $warning)
                                                    <p>{{ $warning }}</p>
                                                @endforeach
                                            </x-ui.alert>
                                        @endif
                                        @error('file.'.$file->id) <p class="text-sm text-red-700 mt-2">{{ $message }}</p> @enderror
                                        <div class="mt-2">
                                            @if (isset($downloadUrls[$file->id]))
                                                <a href="{{ $downloadUrls[$file->id] }}" class="btn btn-primary btn-sm">Download (once, until {{ $file->expires_at->format('H:i') }})</a>
                                            @elseif ($file->status === \App\Models\AgentFile::PREVIEW && ! $file->isExpired() && $on)
                                                <x-ui.button size="sm" wire:click="createFile({{ $file->id }})" wire:loading.attr="disabled">Create file</x-ui.button>
                                            @elseif ($file->status === \App\Models\AgentFile::DOWNLOADED)
                                                <span class="cell-muted">Downloaded. Ask again for a new copy.</span>
                                            @else
                                                <span class="cell-muted">Expired. Ask the assistant to prepare it again.</span>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </li>
                        @endforeach
                        @if ($working)
                            <li class="agent-msg agent-msg-assistant">
                                <p class="ui-label">Assistant</p>
                                <p class="cell-muted">Working out the answer…</p>
                            </li>
                        @elseif ($cancelled)
                            <li class="agent-msg agent-msg-assistant">
                                <p class="cell-muted">This answer was stopped.</p>
                            </li>
                        @endif
                    </ol>
                @endif
            </x-ui.card>

            @if ($on)
                <x-ui.card>
                    <form wire:submit="ask" class="space-y-3">
                        <x-ui.textarea label="Your question" wire:model="question" rows="3" maxlength="{{ $maxChars }}" :hint="'Up to '.number_format($maxChars).' characters. Do not type customers\' names, phone numbers or account numbers.'" :disabled="$working" />
                        <div class="flex justify-end">
                            <x-ui.button type="submit" variant="primary" icon="send" loading="ask" :disabled="$working">Ask</x-ui.button>
                        </div>
                    </form>
                </x-ui.card>
            @endif
        </div>
    </div>
</div>
