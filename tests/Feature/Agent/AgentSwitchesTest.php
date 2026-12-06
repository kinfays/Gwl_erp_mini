<?php

namespace Tests\Feature\Agent;

use App\Jobs\Agent\RunAgentTurn;
use App\Livewire\Agent\Assistant;
use App\Livewire\Agent\Settings;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\AgentSwitch;
use App\Models\AuditLog;
use App\Services\Agent\AgentAccess;
use App\Services\Agent\AgentOrchestrator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Agent\FakeAgentGateway;

/** The switches (docs/24-agent-platform.md): deploy flags, master, module, the central page and the emergency command. */
class AgentSwitchesTest extends AgentTestCase
{
    public function test_everything_starts_off_after_the_migration(): void
    {
        $this->assertSame(['commercial' => false, 'global' => false], AgentSwitch::query()->orderBy('scope')->pluck('enabled', 'scope')->map(fn ($on) => (bool) $on)->all());
        $this->assertFalse($this->access()->allows($this->rcom(), 'commercial'));
    }

    public function test_the_master_switch_off_refuses_everything(): void
    {
        $this->publishMonth($this->sampleMonth());
        $rcom = $this->rcom();
        $this->switches(['global' => false, 'commercial' => true]);

        $this->assertFalse($this->access()->allows($rcom, 'commercial'));

        try {
            $this->ask($rcom, 'How did we do?');
            $this->fail('A question was accepted with the master switch off.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        Livewire::actingAs($rcom)->test(Assistant::class, ['module' => 'commercial'])
            ->assertSee('The assistant is switched off by an administrator.')
            ->assertDontSee('Your question');
        $this->assertSame([], $this->gateway->requests);
        $this->assertSame(0, AgentRun::query()->count());
    }

    public function test_one_module_off_leaves_another_module_on(): void
    {
        $this->registerDummy();
        $this->switches(['global' => true, 'commercial' => false, 'dummy' => true]);
        $rcom = $this->rcom();

        $this->assertFalse($this->access()->allows($rcom, 'commercial'));
        $this->assertTrue($this->access()->allows($rcom, 'dummy'));

        $this->gateway->reply(FakeAgentGateway::tools(['get_dummy']), FakeAgentGateway::text('The dummy value is in.'));
        $run = $this->ask($rcom, 'What is the dummy value?', module: 'dummy');

        $this->assertSame(AgentRun::DONE, $run->status);
        $this->assertSame('The dummy value is in.', AgentMessage::query()->where('role', 'assistant')->value('body'));
    }

    public function test_only_super_admin_manages_the_switches_and_each_change_is_audited(): void
    {
        $admin = $this->homeless('AD0001', ['admin']);
        $this->actingAs($admin)->get(route('agent.settings'))->assertForbidden();

        Livewire::actingAs($admin)->test(Settings::class)->assertForbidden();
        $this->assertFalse($this->access()->mayManage($admin));

        $super = $this->superAdmin();
        $this->actingAs($super)->get(route('agent.settings'))->assertOk()->assertSee('Master switch');

        Livewire::actingAs($super)->test(Settings::class)
            ->set('reasons.global', 'Pilot starts')
            ->call('turn', 'global', true)
            ->call('turn', 'commercial', true);

        $this->assertTrue((bool) AgentSwitch::query()->where('scope', 'global')->value('enabled'));
        $this->assertTrue($this->access()->switchedOn('commercial'));

        $row = AuditLog::query()->where('action', 'agent_switch_on')->where('target_id', AgentSwitch::query()->where('scope', 'global')->value('id'))->firstOrFail();
        $this->assertSame($super->id, (int) $row->user_id);
        $this->assertSame(['enabled' => false], $row->old_values);
        $this->assertSame(['enabled' => true], $row->new_values);
        $this->assertSame(['scope' => 'global', 'actor' => 'user', 'reason' => 'Pilot starts'], $row->metadata);
    }

    public function test_switching_off_mid_run_stops_the_run(): void
    {
        $this->publishMonth($this->sampleMonth());
        $this->switchOn();
        $rcom = $this->rcom();

        foreach (['commercial', 'global'] as $scope) {
            $this->switchOn();
            $this->gateway->clear();
            $this->gateway->beforeReply = function (int $call) use ($scope) {
                if ($call === 2) {
                    $this->switches([$scope => false]);
                }
            };
            $this->gateway->reply(FakeAgentGateway::tools(['get_my_scope']), FakeAgentGateway::tools(['get_my_scope']), FakeAgentGateway::text('Never stored.'));

            $run = $this->ask($rcom, 'Tell me about '.$scope);

            $this->assertSame(AgentRun::CANCELLED, $run->status, $scope);
            $this->assertSame('switched_off', $run->end_code);
            $this->assertCount(2, $this->gateway->requests, 'no model call after the switch went off');
            $this->assertSame(0, AgentMessage::query()->where('body', 'Never stored.')->count());
        }
    }

    public function test_a_queued_run_does_nothing_when_the_switch_went_off_after_queueing(): void
    {
        Queue::fake();
        $this->switchOn();
        $rcom = $this->rcom();

        $run = $this->ask($rcom, 'How did we do?');
        $this->assertSame(AgentRun::QUEUED, $run->status);

        $jobs = Queue::pushed(RunAgentTurn::class);
        $this->assertCount(1, $jobs);

        $this->switches(['commercial' => false]);
        $jobs->first()->handle(app(AgentOrchestrator::class));

        $this->assertSame(AgentRun::CANCELLED, $run->fresh()->status);
        $this->assertSame([], $this->gateway->requests);
    }

    public function test_turning_a_switch_off_cancels_unfinished_runs_of_that_scope(): void
    {
        Queue::fake();
        $this->switchOn();
        $run = $this->ask($this->rcom(), 'Queued question');

        $this->access()->setSwitch('commercial', false, $this->superAdmin());

        $this->assertSame(AgentRun::CANCELLED, $run->fresh()->status);
    }

    public function test_the_emergency_command(): void
    {
        $this->switchOn();

        $this->artisan('agent:switch', ['state' => 'off', '--module' => 'commercial', '--reason' => 'Incident'])->assertSuccessful();
        $this->assertFalse((bool) AgentSwitch::query()->where('scope', 'commercial')->value('enabled'));
        $this->assertTrue((bool) AgentSwitch::query()->where('scope', 'global')->value('enabled'));

        $this->artisan('agent:switch', ['state' => 'off'])->assertSuccessful();
        $this->assertFalse((bool) AgentSwitch::query()->where('scope', 'global')->value('enabled'));

        $row = AuditLog::query()->where('action', 'agent_switch_off')->latest('id')->firstOrFail();
        $this->assertNull($row->user_id);
        $this->assertSame('command', $row->metadata['actor']);
        $this->assertSame('global', $row->metadata['scope']);

        $this->artisan('agent:switch', ['state' => 'off', '--module' => 'nonsense'])->assertFailed();
        $this->artisan('agent:switch', ['state' => 'maybe'])->assertExitCode(2);
    }

    public function test_the_central_page_lists_only_registered_modules_and_their_data_categories(): void
    {
        $super = $this->superAdmin();

        Livewire::actingAs($super)->test(Settings::class)
            ->assertSee('Commercial')
            ->assertSee('Sales, billing and collection totals per district and region')
            ->assertSee('gwl.commercial_agent_enabled')
            ->assertDontSee('Dummy');

        $this->registerDummy();

        Livewire::actingAs($super)->test(Settings::class)->assertSee('Dummy values (test only)');
        $this->assertSame(['commercial', 'dummy'], array_column($this->access()->status()['modules'], 'slug'));
    }

    public function test_with_the_deploy_flag_off_the_routes_do_not_exist(): void
    {
        $this->assertTrue(Route::has('commercial.assistant'));
        $this->assertTrue(Route::has('agent.settings'));

        $this->setEnv('GWL_AGENT_ENABLED', 'false');
        $this->refreshApplication();

        try {
            $this->assertFalse(Route::has('commercial.assistant'));
            $this->assertFalse(Route::has('agent.settings'));
            $this->assertFalse(app(AgentAccess::class)->moduleDeployed('commercial'));
        } finally {
            $this->setEnv('GWL_AGENT_ENABLED', 'true');
        }
    }

    public function test_with_the_commercial_flag_off_only_its_route_is_gone(): void
    {
        $this->setEnv('GWL_COMMERCIAL_AGENT_ENABLED', 'false');
        $this->refreshApplication();

        try {
            $this->assertFalse(Route::has('commercial.assistant'));
            $this->assertTrue(Route::has('agent.settings'));
        } finally {
            $this->setEnv('GWL_COMMERCIAL_AGENT_ENABLED', 'true');
        }
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
}
