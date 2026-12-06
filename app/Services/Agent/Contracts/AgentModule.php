<?php

namespace App\Services\Agent\Contracts;

use App\Models\User;

/**
 * What a module supplies to plug an assistant into the agent platform (docs/24-agent-platform.md, "Adding a module").
 * Registered in AgentModuleRegistry (AppServiceProvider). A module's assistant only ever uses the tools it declares here.
 */
interface AgentModule
{
    /** The module slug (also its switch scope), e.g. `commercial`. */
    public function slug(): string;

    /** The name people see, e.g. "Commercial". */
    public function label(): string;

    /** The permission a person needs to use this assistant, e.g. `commercial.use_agent`. */
    public function usePermission(): string;

    /** @return list<string> the config keys of this module's deploy flags (besides gwl.agent_enabled), all must be true. */
    public function deployFlags(): array;

    /**
     * Whether this person may use the assistant at all, apart from the switches and flags: the use permission, ordinary
     * module access and some reach in the module. AgentAccess::allows() asks it last; never call it on its own.
     */
    public function userMayUse(User $user): bool;

    /**
     * The read-only tools this person may call (a tool needing a permission they lack is left out).
     *
     * @return list<AgentTool>
     */
    public function tools(User $user): array;

    /** Module-specific rules added after the platform system prompt. */
    public function systemPromptAddendum(): string;

    /** @return list<string> a few example questions shown on the screen. */
    public function suggestedQuestions(User $user): array;

    /** @return list<string> extra field names that must never reach the model (on top of AgentPayloadGuard's own list). */
    public function sensitiveFields(): array;

    /** @return list<string> plain-language list of what this module sends to the model (central page, docs, data protection). */
    public function dataCategories(): array;

    /**
     * The report slots this module offers (docs/24-agent-platform.md, Reports); empty means no prepare_report tool. A slot
     * the person may not use is filtered out by DocumentSlot::availableTo().
     *
     * @return list<DocumentSlot>
     */
    public function documentSlots(): array;
}
