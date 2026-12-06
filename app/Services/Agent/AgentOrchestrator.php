<?php

namespace App\Services\Agent;

use App\Jobs\Agent\RunAgentTurn;
use App\Models\AgentConversation;
use App\Models\AgentFile;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\User;
use App\Services\Agent\Contracts\AgentModelGateway;
use App\Services\Agent\Contracts\AgentModule;
use App\Services\Agent\Contracts\AgentTool;
use App\Services\Agent\Reports\AgentReportService;
use App\Services\Agent\Reports\PrepareReportTool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The tool-use loop of an assistant (docs/24-agent-platform.md). Two halves:
 *  - ask(): in the request. Checks AgentAccess, the question's length and the person's rate limit, stores the question and
 *    a queued AgentRun, and dispatches RunAgentTurn with the run id only.
 *  - execute(): in the queued job. Re-asks AgentAccess before every step (so a switch turned off mid-run stops it), calls
 *    the model, runs the module's own tools (arguments validated on the server, results through AgentPayloadGuard) and
 *    stores the final text. A run that hits a limit (steps, time, output) ends with a plain message, never a partial guess.
 * Nothing written to agent_runs, a log line or an exception carries the question, the answer, a figure or a name.
 */
class AgentOrchestrator
{
    /** How many earlier messages of the conversation are sent back with a new question (text only). */
    public const HISTORY_MESSAGES = 12;

    public const MESSAGES = [
        'refused' => 'The assistant cannot answer that question. Try asking about the figures of this module in another way.',
        'step_limit' => 'That question needed more steps than the assistant is allowed. Try a narrower question, for one month or one district.',
        'timeout' => 'The assistant took too long to answer. Try a narrower question, for one month or one district.',
        'output_limit' => 'The answer would have been too long. Try a narrower question, for one month or one district.',
        'gateway_error' => 'The assistant could not be reached just now. Please try again in a few minutes.',
        'not_configured' => 'The assistant is not set up on this server yet. Please tell the ICT team.',
    ];

    public function __construct(
        protected AgentAccess $access,
        protected AgentModuleRegistry $modules,
        protected AgentModelGateway $gateway,
        protected AgentPayloadGuard $guard,
        protected SystemPrompt $prompt,
        protected AgentReportService $reports,
    ) {}

    public static function rateKey(User $user): string
    {
        return 'agent-ask:'.$user->getKey();
    }

    // ------------------------------------------------------------------ in the request

    public function ask(User $user, string $module, ?int $conversationId, string $question): AgentRun
    {
        abort_unless($this->access->allows($user, $module), 403, 'The assistant is switched off.');

        $question = trim($question);
        $max = max(10, (int) config('gwl.agent_max_input_chars', 2000));

        if ($question === '') {
            throw ValidationException::withMessages(['question' => 'Type a question first.']);
        }

        if (mb_strlen($question) > $max) {
            throw ValidationException::withMessages(['question' => 'Keep the question under '.number_format($max).' characters.']);
        }

        $conversation = $conversationId
            ? AgentConversation::query()->ownedBy($user, $module)->whereKey($conversationId)->first()
            : null;

        if ($conversationId && ! $conversation) {
            abort(404);
        }

        if ($conversation && AgentRun::query()->where('conversation_id', $conversation->id)->whereIn('status', AgentRun::WORKING)->exists()) {
            throw ValidationException::withMessages(['question' => 'Wait for the answer to your last question first.']);
        }

        $perMinute = max(1, (int) config('gwl.agent_rate_limit_per_minute', 6));

        if (! RateLimiter::attempt(self::rateKey($user), $perMinute, fn () => true, 60)) {
            throw ValidationException::withMessages(['question' => 'You have asked a lot of questions in the last minute. Wait a moment and try again.']);
        }

        $run = DB::transaction(function () use ($user, $module, $conversation, $question) {
            $conversation ??= AgentConversation::query()->create(['user_id' => $user->getKey(), 'module' => $module]);
            $conversation->messages()->create(['role' => AgentMessage::USER, 'body' => $question]);
            $conversation->forceFill(['last_message_at' => now()])->save();

            return AgentRun::query()->create([
                'user_id' => $user->getKey(),
                'conversation_id' => $conversation->id,
                'module' => $module,
                'status' => AgentRun::QUEUED,
            ]);
        });

        RunAgentTurn::dispatch($run->id)->afterCommit();

        return $run;
    }

    // ------------------------------------------------------------------ in the queued job

    public function execute(int $runId): void
    {
        // Claim the run once: a second delivery of the same job does nothing.
        $claimed = AgentRun::query()->whereKey($runId)->where('status', AgentRun::QUEUED)
            ->update(['status' => AgentRun::RUNNING, 'started_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $run = AgentRun::query()->with(['user', 'conversation'])->findOrFail($runId);
        $user = $run->user;
        $module = $this->modules->find($run->module);
        $startedAt = microtime(true);
        $state = ['steps' => 0, 'input' => 0, 'output' => 0, 'tools' => [], 'calls' => []];

        if (! $module || ! $run->conversation || ! $this->access->allows($user, $run->module)) {
            $this->cancel($run, $state, $startedAt);

            return;
        }

        /** @var array<string, AgentTool> $tools */
        $tools = collect($module->tools($user))->keyBy(fn (AgentTool $tool) => $tool->name())->all();

        // The platform's report tool, for a module that offers document slots (docs/24-agent-platform.md, Reports).
        if ($this->reports->enabled($module) && $this->reports->slotsFor($module, $user) !== []) {
            $tools['prepare_report'] = new PrepareReportTool($module, $run, $user, $this->reports);
        }
        $request = [
            'system' => $this->prompt->blocks($module),
            'messages' => $this->history($run->conversation),
            'tools' => array_values(array_map(fn (AgentTool $tool) => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'input_schema' => $tool->inputSchema(),
            ], $tools)),
            'max_tokens' => max(512, (int) config('gwl.agent_max_output_tokens', 8000)),
        ];
        $maxSteps = max(1, (int) config('gwl.agent_max_steps', 8));
        // The wall-clock limit of the whole answer (the application clock, so it can be tested).
        $deadline = now()->addSeconds(max(10, (int) config('gwl.agent_run_timeout_seconds', 240)));

        while (true) {
            if (! $this->access->allows($user, $run->module) || ! $this->stillWorking($run)) {
                $this->cancel($run, $state, $startedAt);

                return;
            }

            if (now()->greaterThan($deadline)) {
                $this->limit($run, $state, $startedAt, 'timeout');

                return;
            }

            try {
                $response = $this->gateway->send($request);
            } catch (AgentGatewayException $exception) {
                $code = $exception->reason === 'not_configured' ? 'not_configured' : 'gateway_error';
                $this->finish($run, $state, $startedAt, AgentRun::FAILED, self::MESSAGES[$code], $exception->reason);

                return;
            }

            $state['input'] += (int) ($response['usage']['input_tokens'] ?? 0);
            $state['output'] += (int) ($response['usage']['output_tokens'] ?? 0);
            $stop = $response['stop_reason'] ?? null;
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];

            if ($stop === 'refusal') {
                $this->finish($run, $state, $startedAt, AgentRun::DONE, self::MESSAGES['refused'], 'refused');

                return;
            }

            if ($stop === 'max_tokens') {
                $this->limit($run, $state, $startedAt, 'output_limit');

                return;
            }

            $uses = array_values(array_filter($content, fn ($block) => ($block['type'] ?? null) === 'tool_use'));

            if ($stop !== 'tool_use' || $uses === []) {
                $text = trim(implode("\n\n", array_map(
                    fn ($block) => (string) $block['text'],
                    array_filter($content, fn ($block) => ($block['type'] ?? null) === 'text')
                )));

                $this->finish($run, $state, $startedAt, AgentRun::DONE, $text !== '' ? $text : 'The assistant has no answer to that question.', null);

                return;
            }

            if ($maxSteps < $state['steps'] + count($uses)) {
                $this->limit($run, $state, $startedAt, 'step_limit');

                return;
            }

            $request['messages'][] = ['role' => 'assistant', 'content' => $this->wire($content)];
            $results = [];

            foreach ($uses as $use) {
                $state['steps']++;
                $results[] = $this->runTool($module, $tools, $user, $use, $state);
            }

            $request['messages'][] = ['role' => 'user', 'content' => $results];
        }
    }

    /**
     * Runs one tool call and returns its tool_result block. The tool must be one the module declared for this person; its
     * arguments are validated again here; a 403/404 from the module's scope becomes "not_available"; its result passes
     * AgentPayloadGuard or is withheld.
     *
     * @param  array<string, AgentTool>  $tools
     */
    protected function runTool(AgentModule $module, array $tools, User $user, array $use, array &$state): array
    {
        $name = (string) ($use['name'] ?? '');
        $arguments = is_array($use['input'] ?? null) ? $use['input'] : [];
        $state['tools'][] = $name;
        $state['calls'][] = ['name' => $name, 'arguments' => $this->safeArguments($arguments)];
        $reply = fn (array $payload, bool $error = false) => [
            'type' => 'tool_result',
            'tool_use_id' => (string) ($use['id'] ?? ''),
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_error' => $error,
        ];

        $tool = $tools[$name] ?? null;

        if (! $tool) {
            return $reply(['status' => 'unknown_tool', 'message' => 'There is no such tool. Use only the tools you were given.'], true);
        }

        $validator = Validator::make($arguments, $tool->rules());

        if ($validator->fails()) {
            return $reply(['status' => 'invalid_arguments', 'fields' => array_keys($validator->errors()->toArray())], true);
        }

        try {
            $result = $tool->run($user, $validator->validated());
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            // Outside the person's reach or permission: the same answer for both, so nothing is learnt from the difference.
            return $reply(['status' => 'not_available']);
        } catch (Throwable $exception) {
            // Counts only: the exception message could hold a figure or a name.
            Log::warning('agent.tool_failed', ['module' => $module->slug(), 'tool' => $name, 'exception' => $exception::class]);

            return $reply(['status' => 'tool_failed', 'message' => 'This information could not be read just now.'], true);
        }

        $checked = $this->guard->check($module, $tool, $result);

        if (! $checked['ok']) {
            return $reply(['status' => 'withheld', 'message' => 'This result was withheld by the server.'], true);
        }

        return $reply($checked['result']);
    }

    /** The earlier messages of the conversation as text turns, ending with the person's newest question. */
    protected function history(AgentConversation $conversation): array
    {
        $messages = $conversation->messages()->reorder('id', 'desc')->limit(self::HISTORY_MESSAGES)->get()->reverse()->values();
        $turns = [];

        foreach ($messages as $message) {
            $role = $message->role === AgentMessage::ASSISTANT ? 'assistant' : 'user';

            if ($turns !== [] && $turns[array_key_last($turns)]['role'] === $role) {
                $turns[array_key_last($turns)]['content'] .= "\n\n".$message->body;

                continue;
            }

            $turns[] = ['role' => $role, 'content' => (string) $message->body];
        }

        while ($turns !== [] && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        return $turns;
    }

    /** The assistant's content blocks sent back unchanged, except that an empty tool input must be a JSON object. */
    protected function wire(array $content): array
    {
        return array_map(function (array $block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? []) === []) {
                $block['input'] = new stdClass;
            }

            return $block;
        }, $content);
    }

    /** Tool arguments as stored with the message: scalars only, short. */
    protected function safeArguments(array $arguments): array
    {
        return collect($arguments)
            ->filter(fn ($value, $key) => is_string($key) && (is_scalar($value) || $value === null))
            ->map(fn ($value) => is_string($value) ? mb_substr($value, 0, 40) : $value)
            ->all();
    }

    protected function stillWorking(AgentRun $run): bool
    {
        return AgentRun::query()->whereKey($run->id)->where('status', AgentRun::RUNNING)->exists();
    }

    protected function cancel(AgentRun $run, array $state, float $startedAt): void
    {
        $this->counters($run, $state, $startedAt, AgentRun::CANCELLED, 'switched_off');
    }

    protected function limit(AgentRun $run, array $state, float $startedAt, string $code): void
    {
        $this->finish($run, $state, $startedAt, AgentRun::LIMITED, self::MESSAGES[$code], $code);
    }

    protected function finish(AgentRun $run, array $state, float $startedAt, string $status, string $text, ?string $code): void
    {
        DB::transaction(function () use ($run, $state, $startedAt, $status, $text, $code) {
            // A switch turned off while the model was thinking: the run was cancelled meanwhile, keep it so.
            if (! $this->stillWorking($run)) {
                return;
            }

            $message = $run->conversation->messages()->create([
                'role' => AgentMessage::ASSISTANT,
                'body' => $text,
                'tool_calls' => $state['calls'] !== [] ? $state['calls'] : null,
            ]);
            // A report previewed during this run is shown under this answer.
            AgentFile::query()->where('run_id', $run->id)->whereNull('message_id')->update(['message_id' => $message->id]);
            $run->conversation->forceFill(['last_message_at' => now()])->save();
            $this->counters($run, $state, $startedAt, $status, $code);
        });
    }

    protected function counters(AgentRun $run, array $state, float $startedAt, string $status, ?string $code): void
    {
        AgentRun::query()->whereKey($run->id)->whereIn('status', [AgentRun::QUEUED, AgentRun::RUNNING])->update([
            'status' => $status,
            'end_code' => $code,
            'steps' => $state['steps'],
            'tool_names' => json_encode(array_values(array_unique($state['tools']))),
            'input_tokens' => $state['input'],
            'output_tokens' => $state['output'],
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'finished_at' => now(),
        ]);
    }
}
