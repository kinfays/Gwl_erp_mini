<?php

namespace App\Services\Agent\Contracts;

use App\Models\User;

/**
 * One read-only tool of a module's assistant (docs/24-agent-platform.md). A tool takes the acting user and validated
 * arguments, calls ONE existing service of its module (which applies the user's scope) and returns arrays and scalars only.
 * It never writes, never works out a figure of its own and never returns a customer's personal data. Its result is checked
 * by AgentPayloadGuard against allowedFields() before the model sees it.
 */
interface AgentTool
{
    /** snake_case name the model calls, e.g. `get_rankings`. */
    public function name(): string;

    /** What the tool returns and when to use it (sent to the model). */
    public function description(): string;

    /** @return array<string, mixed> JSON schema (type object) of the arguments, sent to the model. */
    public function inputSchema(): array;

    /** @return array<string, mixed> Laravel validation rules of the arguments (checked again on the server). */
    public function rules(): array;

    /**
     * The shape of the result the model may see: nested field names, `true` for a scalar leaf, `'*'` for any key (list
     * items, or a map keyed by month or district). Anything else in a result makes AgentPayloadGuard withhold it.
     *
     * @return array<string, mixed>
     */
    public function allowedFields(): array;

    /** @return array<string, mixed> */
    public function run(User $user, array $arguments): array;
}
