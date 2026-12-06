<?php

namespace App\Services\Agent;

use RuntimeException;

/**
 * A model call that failed, with a fixed code only (not_configured, rate_limited, unreachable, timeout, api_error,
 * gateway_error). The API's own message is never kept: it could echo request content, and the key must never reach a log.
 */
class AgentGatewayException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The assistant could not reach the model ('.$reason.').');
    }
}
