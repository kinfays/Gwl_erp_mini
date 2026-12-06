<?php

namespace Tests\Support\Agent;

use App\Services\Agent\AgentGatewayException;
use App\Services\Agent\Contracts\AgentModelGateway;
use Closure;

/**
 * Stands in for AnthropicGateway in every test: no network. Records each request body exactly as it would be sent and
 * answers with scripted replies (a text answer by default). `$beforeReply` runs before each reply (e.g. to switch the
 * assistant off mid-run); a reply that is an AgentGatewayException is thrown.
 */
class FakeAgentGateway implements AgentModelGateway
{
    /** @var list<array> */
    public array $requests = [];

    /** @var list<array|AgentGatewayException|Closure> */
    protected array $replies = [];

    public ?Closure $beforeReply = null;

    public function reply(array|AgentGatewayException|Closure ...$replies): static
    {
        array_push($this->replies, ...$replies);

        return $this;
    }

    /** Forgets the recorded requests and the replies not used yet. */
    public function clear(): static
    {
        $this->requests = [];
        $this->replies = [];
        $this->beforeReply = null;

        return $this;
    }

    public function send(array $request): array
    {
        // What would go over the wire (objects such as an empty tool input become {}).
        $this->requests[] = json_decode(json_encode($request, JSON_THROW_ON_ERROR), true);

        if ($this->beforeReply) {
            ($this->beforeReply)(count($this->requests), $request);
        }

        $reply = array_shift($this->replies) ?? self::text('Done.');

        if ($reply instanceof Closure) {
            $reply = $reply($request);
        }

        if ($reply instanceof AgentGatewayException) {
            throw $reply;
        }

        return $reply;
    }

    /** Every request body, as one JSON string (for "this never appears" assertions). */
    public function bodies(): string
    {
        return json_encode($this->requests, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The tool_result contents of every request, decoded, keyed by tool_use id. */
    public function toolResults(): array
    {
        $results = [];

        foreach ($this->requests as $request) {
            foreach ($request['messages'] as $message) {
                foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
                    if (($block['type'] ?? null) === 'tool_result') {
                        $results[$block['tool_use_id']] = json_decode($block['content'], true);
                    }
                }
            }
        }

        return $results;
    }

    public static function text(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]];
    }

    /** @param  list<array{0: string, 1?: array, 2?: string}>  $calls  [name, input, id] */
    public static function tools(array ...$calls): array
    {
        static $n = 0;
        $content = [['type' => 'text', 'text' => 'Let me look.']];

        foreach ($calls as $call) {
            $content[] = ['type' => 'tool_use', 'id' => $call[2] ?? 'toolu_'.(++$n), 'name' => $call[0], 'input' => $call[1] ?? []];
        }

        return ['content' => $content, 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 200, 'output_tokens' => 30]];
    }

    public static function stop(string $reason): array
    {
        return ['content' => [], 'stop_reason' => $reason, 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]];
    }
}
