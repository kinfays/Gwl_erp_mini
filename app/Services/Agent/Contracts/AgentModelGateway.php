<?php

namespace App\Services\Agent\Contracts;

/**
 * The way to the model (docs/24-agent-platform.md). AnthropicGateway is the only implementation that reaches the network;
 * tests bind Tests\Support\Agent\FakeAgentGateway.
 *
 * The request is the Messages API body in wire format (snake_case): system, messages, tools, max_tokens. The model id,
 * key, timeout and fallbacks are the gateway's own business (config). The answer is
 * ['content' => list of content blocks in wire format, 'stop_reason' => string, 'usage' => ['input_tokens' => int,
 * 'output_tokens' => int]]. A failure throws AgentGatewayException carrying a fixed code, never the API's message.
 */
interface AgentModelGateway
{
    /**
     * @param  array{system: array, messages: array, tools: array, max_tokens: int}  $request
     * @return array{content: list<array<string, mixed>>, stop_reason: string|null, usage: array{input_tokens: int, output_tokens: int}}
     */
    public function send(array $request): array;
}
