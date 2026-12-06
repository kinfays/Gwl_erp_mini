<?php

namespace Tests\Support\Agent;

use App\Models\User;
use App\Services\Agent\Contracts\AgentModule;
use App\Services\Agent\Contracts\AgentTool;

/**
 * A test-only module (never registered by the application): shows that one module's switch does not affect another's
 * and that the central page lists exactly the registered modules.
 */
class DummyAgentModule implements AgentModule
{
    public const SLUG = 'dummy';

    public function slug(): string
    {
        return self::SLUG;
    }

    public function label(): string
    {
        return 'Dummy';
    }

    public function usePermission(): string
    {
        return 'dummy.use_agent';
    }

    public function deployFlags(): array
    {
        return [];
    }

    public function userMayUse(User $user): bool
    {
        return true;
    }

    public function tools(User $user): array
    {
        return [new class implements AgentTool
        {
            public function name(): string
            {
                return 'get_dummy';
            }

            public function description(): string
            {
                return 'A dummy value.';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => new \stdClass];
            }

            public function rules(): array
            {
                return [];
            }

            public function allowedFields(): array
            {
                return ['value' => true];
            }

            public function run(User $user, array $arguments): array
            {
                return ['value' => 'dummy value'];
            }
        }];
    }

    public function systemPromptAddendum(): string
    {
        return 'Dummy module.';
    }

    public function suggestedQuestions(User $user): array
    {
        return ['What is the dummy value?'];
    }

    public function sensitiveFields(): array
    {
        return [];
    }

    public function dataCategories(): array
    {
        return ['Dummy values (test only)'];
    }

    public function documentSlots(): array
    {
        return [];
    }
}
