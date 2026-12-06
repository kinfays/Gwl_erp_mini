<?php

namespace App\Livewire\Agent;

use App\Models\AgentConversation;
use App\Models\AgentRun;
use App\Models\User;
use App\Services\Agent\AgentAccess;
use App\Services\Agent\AgentModuleRegistry;
use App\Services\Agent\AgentOrchestrator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The assistant screen of one module (docs/24-agent-platform.md), shared by every module and locked to the one it was
 * opened for. A question is stored and answered by the queued RunAgentTurn; the screen polls while an answer is being worked
 * out. AgentAccess is asked on every render and every action: when an administrator switches the assistant off, the input
 * disappears and a notice says so. A person only ever sees and deletes their own conversations of this module.
 */
class Assistant extends Component
{
    public const OFF_NOTICE = 'The assistant is switched off by an administrator.';

    #[Locked]
    public string $module = '';

    #[Locked]
    public ?int $conversationId = null;

    public string $question = '';

    public function mount(string $module): void
    {
        abort_unless(app(AgentModuleRegistry::class)->has($module), 404);
        $this->module = $module;
        $found = app(AgentModuleRegistry::class)->find($module);
        // Not this person's assistant at all (permission, module access, reach): 403. Switched off: the notice instead.
        abort_unless($found->userMayUse($this->actor()), 403);
    }

    public function ask(AgentOrchestrator $orchestrator): void
    {
        abort_unless($this->access()->allows($this->actor(), $this->module), 403, self::OFF_NOTICE);
        $run = $orchestrator->ask($this->actor(), $this->module, $this->conversationId, $this->question);
        $this->conversationId = (int) $run->conversation_id;
        $this->question = '';
    }

    public function useSuggestion(int $index): void
    {
        $suggestions = $this->suggestions();
        $this->question = $suggestions[$index] ?? $this->question;
    }

    public function openConversation(int $id): void
    {
        $this->conversationId = (int) $this->owned()->whereKey($id)->firstOrFail()->id;
    }

    public function newConversation(): void
    {
        $this->conversationId = null;
        $this->question = '';
    }

    /** The owner deletes a conversation (and its messages); an answer still being worked out on it is cancelled first. */
    public function deleteConversation(int $id): void
    {
        $conversation = $this->owned()->whereKey($id)->firstOrFail();

        DB::transaction(function () use ($conversation) {
            AgentRun::query()->where('conversation_id', $conversation->id)->whereIn('status', AgentRun::WORKING)
                ->update(['status' => AgentRun::CANCELLED, 'end_code' => 'deleted', 'finished_at' => now()]);
            $conversation->delete();
        });

        if ($this->conversationId === $conversation->id) {
            $this->conversationId = null;
        }
    }

    public function render()
    {
        $on = $this->access()->allows($this->actor(), $this->module);
        $conversation = $this->conversationId ? $this->owned()->whereKey($this->conversationId)->first() : null;

        if ($this->conversationId && ! $conversation) {
            $this->conversationId = null;
        }

        $latestRun = $conversation ? AgentRun::query()->where('conversation_id', $conversation->id)->latest('id')->first() : null;

        return view('livewire.agent.assistant', [
            'on' => $on,
            'offNotice' => self::OFF_NOTICE,
            'label' => app(AgentModuleRegistry::class)->find($this->module)?->label() ?? $this->module,
            'conversations' => $this->owned()->orderByDesc('last_message_at')->orderByDesc('id')->limit(30)->get(['id', 'last_message_at', 'created_at']),
            'conversation' => $conversation,
            'messages' => $conversation ? $conversation->messages()->get(['id', 'role', 'body', 'created_at']) : collect(),
            'working' => $on && $latestRun?->isWorking(),
            'cancelled' => $latestRun?->status === AgentRun::CANCELLED,
            'suggestions' => $on ? $this->suggestions() : [],
            'maxChars' => (int) config('gwl.agent_max_input_chars', 2000),
            'retentionDays' => (int) config('gwl.agent_retention_days', 30),
        ]);
    }

    protected function owned()
    {
        return AgentConversation::query()->ownedBy($this->actor(), $this->module);
    }

    /** @return list<string> */
    protected function suggestions(): array
    {
        return array_values(app(AgentModuleRegistry::class)->find($this->module)?->suggestedQuestions($this->actor()) ?? []);
    }

    protected function access(): AgentAccess
    {
        return app(AgentAccess::class);
    }

    protected function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless($user, 403);

        return $user;
    }
}
