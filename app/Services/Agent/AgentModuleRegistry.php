<?php

namespace App\Services\Agent;

use App\Services\Agent\Contracts\AgentModule;

/**
 * The modules that have an assistant (docs/24-agent-platform.md). Filled in AppServiceProvider; a module that is not
 * registered has no assistant, no switch row on the central page and no tools.
 */
class AgentModuleRegistry
{
    /** @var array<string, AgentModule> */
    protected array $modules = [];

    public function register(AgentModule $module): void
    {
        $this->modules[$module->slug()] = $module;
    }

    public function find(string $slug): ?AgentModule
    {
        return $this->modules[$slug] ?? null;
    }

    public function has(string $slug): bool
    {
        return isset($this->modules[$slug]);
    }

    /** @return array<string, AgentModule> */
    public function all(): array
    {
        return $this->modules;
    }
}
