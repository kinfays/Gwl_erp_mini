<?php

namespace App\Services\Agent;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\RequestOptions;
use App\Services\Agent\Contracts\AgentModelGateway;
use GuzzleHttp\Client as GuzzleClient;
use Throwable;

/**
 * THE ONLY class that talks to the model API (docs/24-agent-platform.md), through the official Anthropic PHP SDK. Model id,
 * key, timeout and output size come from config/gwl.php (GWL_AGENT_*). The key is passed straight to the SDK and is never
 * logged, put in an exception message or returned. Failures become AgentGatewayException with a fixed code; the SDK's own
 * exception (which could echo request content) is not chained.
 *
 * Uses the beta Messages endpoint so that, when gwl.agent_fallbacks is on, a request the model declines for policy reasons
 * is retried by the API on its default fallback model. tool_choice is always `auto` (forced tool use is refused by the
 * current models). OpenTelemetry tracing of the SDK is switched off so request content never reaches a tracer.
 */
class AnthropicGateway implements AgentModelGateway
{
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function send(array $request): array
    {
        $key = (string) config('gwl.agent_api_key');

        if ($key === '') {
            throw new AgentGatewayException('not_configured');
        }

        try {
            $client = new Client(
                apiKey: $key,
                requestOptions: RequestOptions::with(
                    transporter: new GuzzleClient([
                        'timeout' => max(5, (int) config('gwl.agent_timeout_seconds', 90)),
                        'connect_timeout' => 10,
                    ]),
                    maxRetries: 2,
                ),
                openTelemetry: false,
            );

            $arguments = [
                'maxTokens' => (int) $request['max_tokens'],
                'messages' => $request['messages'],
                'model' => (string) config('gwl.agent_model', 'claude-sonnet-5-5'),
                'system' => $request['system'],
                'tools' => $request['tools'],
                'toolChoice' => ['type' => 'auto'],
            ];

            if (config('gwl.agent_fallbacks', true)) {
                $arguments['fallbacks'] = 'default';
                $arguments['betas'] = [self::FALLBACK_BETA];
            }

            $message = $client->beta->messages->create(...$arguments);
        } catch (RateLimitException) {
            throw new AgentGatewayException('rate_limited');
        } catch (APITimeoutException) {
            throw new AgentGatewayException('timeout');
        } catch (APIConnectionException) {
            throw new AgentGatewayException('unreachable');
        } catch (APIStatusException) {
            throw new AgentGatewayException('api_error');
        } catch (Throwable) {
            throw new AgentGatewayException('gateway_error');
        }

        // Optional SDK properties may be unset, so read the usage through its wire form.
        $usage = json_decode(json_encode($message->usage->jsonSerialize(), JSON_THROW_ON_ERROR), true) ?: [];

        return [
            // Wire format, as arrays (tool inputs of {} come back as [] and are turned back into objects by the orchestrator).
            'content' => array_map(
                fn ($block) => json_decode(json_encode($block->jsonSerialize(), JSON_THROW_ON_ERROR), true),
                $message->content
            ),
            'stop_reason' => $message->stopReason,
            'usage' => [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ],
        ];
    }
}
