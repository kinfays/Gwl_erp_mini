<?php

namespace Tests\Feature\Agent;

use App\Models\AgentRun;
use App\Models\AgentSwitch;
use App\Models\User;
use App\Services\Agent\AgentAccess;
use App\Services\Agent\AgentModuleRegistry;
use App\Services\Agent\AgentOrchestrator;
use App\Services\Agent\Contracts\AgentModelGateway;
use Tests\Feature\Commercial\CommercialTestCase;
use Tests\Support\Agent\DummyAgentModule;
use Tests\Support\Agent\FakeAgentGateway;

/**
 * The agent platform's tests run on the Commercial fixtures (Accra West: Amasaman, Darkuman/ Gbawe, the regional office) with
 * the model replaced by FakeAgentGateway: nothing reaches the API. The switches start OFF (as after the migration).
 */
abstract class AgentTestCase extends CommercialTestCase
{
    protected FakeAgentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAgentGateway;
        $this->app->instance(AgentModelGateway::class, $this->gateway);
    }

    protected function access(): AgentAccess
    {
        return app(AgentAccess::class);
    }

    protected function registerDummy(): void
    {
        app(AgentModuleRegistry::class)->register(new DummyAgentModule);
    }

    /** Sets switch rows directly (no audit row): the tests of setSwitch() itself go through AgentAccess. */
    protected function switches(array $states): void
    {
        foreach ($states as $scope => $on) {
            AgentSwitch::query()->updateOrCreate(['scope' => $scope], ['enabled' => $on]);
        }
    }

    protected function switchOn(string ...$modules): void
    {
        $this->switches(array_fill_keys(['global', ...($modules ?: ['commercial'])], true));
    }

    /** Asks as the user (the job runs on the sync queue) and returns the finished run. */
    protected function ask(User $user, string $question, ?int $conversationId = null, string $module = 'commercial'): AgentRun
    {
        $this->actingAs($user);

        return app(AgentOrchestrator::class)->ask($user, $module, $conversationId, $question)->fresh();
    }
}
