<?php

namespace Tests\Feature\Agent;

use App\Jobs\Agent\RunAgentTurn;
use App\Livewire\Agent\Assistant;
use App\Models\AgentConversation;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Services\Agent\AgentGatewayException;
use App\Services\Agent\AgentOrchestrator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Agent\FakeAgentGateway;

/** The tool-use loop: limits, errors, what is stored and what is queued (docs/24-agent-platform.md). */
class AgentOrchestratorTest extends AgentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->switchOn();
    }

    public function test_a_question_is_answered_with_the_modules_tools_and_only_counters_are_kept_on_the_run(): void
    {
        $this->publishMonth($this->sampleMonth());
        $rcom = $this->rcom();
        $this->gateway->reply(
            FakeAgentGateway::tools(['get_district_kpis', ['month' => '2026-07']]),
            FakeAgentGateway::text('Billing in July 2026 is in.'),
        );

        $run = $this->ask($rcom, 'How did billing go in July?');

        $this->assertSame(AgentRun::DONE, $run->status);
        $this->assertSame(1, $run->steps);
        $this->assertSame(['get_district_kpis'], json_decode($run->getRawOriginal('tool_names'), true));
        $this->assertSame(300, $run->input_tokens);
        $this->assertSame(50, $run->output_tokens);

        $answer = AgentMessage::query()->where('role', 'assistant')->firstOrFail();
        $this->assertSame('Billing in July 2026 is in.', $answer->body);
        $this->assertSame([['name' => 'get_district_kpis', 'arguments' => ['month' => '2026-07']]], $answer->tool_calls);

        // The first request: the system prompt, the question and only read tools of this module.
        $first = $this->gateway->requests[0];
        $this->assertStringContainsString('read-only assistant of the Commercial module', $first['system'][0]['text']);
        $this->assertSame([['role' => 'user', 'content' => 'How did billing go in July?']], $first['messages']);
        $names = array_column($first['tools'], 'name');
        $this->assertContains('get_my_scope', $names);
        // Read tools, plus the platform's report tool (it stores a preview for the person and changes no data).
        foreach ($names as $name) {
            $this->assertTrue(str_starts_with($name, 'get_') || $name === 'prepare_report', $name);
        }
        $this->assertContains('prepare_report', $names);

        // The tool's result went back as data, with the figures written by the module (no pesewas).
        $result = array_values($this->gateway->toolResults())[0];
        $this->assertSame('July 2026', $result['month']);
        $this->assertStringStartsWith('GH¢ ', $result['row']['kpis']['billing']['actual']);
    }

    public function test_the_conversation_history_is_sent_back_with_a_follow_up(): void
    {
        $rcom = $this->rcom();
        $this->gateway->reply(FakeAgentGateway::text('First answer.'), FakeAgentGateway::text('Second answer.'));

        $first = $this->ask($rcom, 'First question');
        $this->ask($rcom, 'Second question', $first->conversation_id);

        $this->assertSame([
            ['role' => 'user', 'content' => 'First question'],
            ['role' => 'assistant', 'content' => 'First answer.'],
            ['role' => 'user', 'content' => 'Second question'],
        ], $this->gateway->requests[1]['messages']);
    }

    public function test_someone_elses_conversation_is_not_found(): void
    {
        $first = $this->ask($this->rcom(), 'Mine');
        $other = $this->officer();

        $this->expectException(NotFoundHttpException::class);
        $this->ask($other, 'Theirs', $first->conversation_id);
    }

    public function test_the_step_limit_ends_the_run_with_a_plain_message(): void
    {
        config(['gwl.agent_max_steps' => 2]);
        $this->gateway->reply(
            FakeAgentGateway::tools(['get_my_scope']),
            FakeAgentGateway::tools(['get_my_scope']),
            FakeAgentGateway::tools(['get_my_scope']),
        );

        $run = $this->ask($this->rcom(), 'Loop forever');

        $this->assertSame(AgentRun::LIMITED, $run->status);
        $this->assertSame('step_limit', $run->end_code);
        $this->assertSame(2, $run->steps);
        $this->assertSame(AgentOrchestrator::MESSAGES['step_limit'], AgentMessage::query()->where('role', 'assistant')->value('body'));
    }

    public function test_the_time_limit_and_output_limit(): void
    {
        $this->gateway->reply(FakeAgentGateway::stop('max_tokens'));
        $this->assertSame('output_limit', $this->ask($this->rcom(), 'Long answer')->end_code);

        config(['gwl.agent_run_timeout_seconds' => 10]);
        $this->gateway->clear();
        $this->gateway->reply(function () {
            $this->travel(30)->seconds();

            return FakeAgentGateway::tools(['get_my_scope']);
        });
        $run = $this->ask($this->officer(), 'Slow answer');
        $this->assertSame(AgentRun::LIMITED, $run->status);
        $this->assertSame('timeout', $run->end_code);
        $this->assertCount(1, $this->gateway->requests, 'no model call after the time limit');
    }

    public function test_a_refusal_and_a_gateway_failure_end_with_a_plain_message(): void
    {
        $this->gateway->reply(FakeAgentGateway::stop('refusal'));
        $run = $this->ask($this->rcom(), 'Something odd');
        $this->assertSame(AgentRun::DONE, $run->status);
        $this->assertSame('refused', $run->end_code);

        $this->gateway->reply(new AgentGatewayException('timeout'));
        $run = $this->ask($this->officer(), 'Another question');
        $this->assertSame(AgentRun::FAILED, $run->status);
        $this->assertSame('timeout', $run->end_code);
        $this->assertSame(AgentOrchestrator::MESSAGES['gateway_error'], AgentMessage::query()->where('role', 'assistant')->latest('id')->value('body'));
    }

    public function test_an_unknown_tool_and_invalid_arguments_are_answered_as_errors(): void
    {
        $this->gateway->reply(
            FakeAgentGateway::tools(['set_target', ['value' => 1], 'toolu_a'], ['get_district_kpis', ['month' => 'July'], 'toolu_b']),
            FakeAgentGateway::text('Done.'),
        );

        $this->ask($this->rcom(), 'Change a target');
        $results = $this->gateway->toolResults();

        $this->assertSame('unknown_tool', $results['toolu_a']['status']);
        $this->assertSame(['status' => 'invalid_arguments', 'fields' => ['month']], $results['toolu_b']);
    }

    public function test_the_rate_limit_and_the_question_length(): void
    {
        config(['gwl.agent_rate_limit_per_minute' => 1, 'gwl.agent_max_input_chars' => 20]);
        $rcom = $this->rcom();

        try {
            $this->ask($rcom, str_repeat('a', 21));
            $this->fail('A question over the limit was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('question', $exception->errors());
        }

        $this->ask($rcom, 'Short question');

        try {
            $this->ask($rcom, 'Another one');
            $this->fail('The rate limit did not apply.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('a lot of questions', $exception->errors()['question'][0]);
        }
    }

    public function test_the_queued_job_carries_the_run_id_only(): void
    {
        Queue::fake();
        $run = $this->ask($this->rcom(), 'Secret question text 7781');

        Queue::assertPushed(RunAgentTurn::class, function (RunAgentTurn $job) use ($run) {
            $payload = serialize($job);

            return $job->runId === $run->id && ! str_contains($payload, 'Secret question');
        });
    }

    public function test_the_screen_asks_polls_and_deletes_only_the_owners_conversations(): void
    {
        $rcom = $this->rcom();
        $this->gateway->reply(FakeAgentGateway::text('An answer on screen.'));

        $component = Livewire::actingAs($rcom)->test(Assistant::class, ['module' => 'commercial'])
            ->assertSee('Your question')
            ->set('question', 'A question on screen')
            ->call('ask')
            ->assertSee('An answer on screen.');

        $conversation = AgentConversation::query()->firstOrFail();
        $theirs = AgentConversation::query()->create(['user_id' => $this->officer()->id, 'module' => 'commercial']);

        $component->call('deleteConversation', $conversation->id);
        $this->assertFalse(AgentConversation::query()->whereKey($conversation->id)->exists());
        $this->assertSame(0, AgentMessage::query()->where('conversation_id', $conversation->id)->count());

        Livewire::actingAs($rcom)->test(Assistant::class, ['module' => 'commercial'])
            ->call('deleteConversation', $theirs->id)
            ->assertNotFound();
        $this->assertTrue(AgentConversation::query()->whereKey($theirs->id)->exists());
    }

    public function test_a_person_without_the_use_permission_cannot_open_the_screen(): void
    {
        $holder = $this->holder('NOAG1', $this->regionalOffice, ['commercial.view']);

        Livewire::actingAs($holder)->test(Assistant::class, ['module' => 'commercial'])->assertForbidden();
        $this->actingAs($holder)->get(route('commercial.assistant'))->assertForbidden();
        $this->actingAs($this->rcom())->get(route('commercial.assistant'))->assertOk()->assertSee('Commercial assistant');
    }

    public function test_prune_removes_old_conversations_and_closes_stale_runs(): void
    {
        $rcom = $this->rcom();
        $this->gateway->reply(FakeAgentGateway::text('Old answer.'));
        $old = $this->ask($rcom, 'Old question');
        AgentConversation::query()->whereKey($old->conversation_id)->update(['last_message_at' => now()->subDays(31)]);
        AgentRun::query()->whereKey($old->id)->update(['created_at' => now()->subDays(31)]);

        Queue::fake();
        $stale = $this->ask($this->officer(), 'Never answered');
        AgentRun::query()->whereKey($stale->id)->update(['created_at' => now()->subHour()]);

        $this->artisan('agent:prune')->assertSuccessful();

        $this->assertFalse(AgentConversation::query()->whereKey($old->conversation_id)->exists());
        $this->assertFalse(AgentRun::query()->whereKey($old->id)->exists());
        $this->assertSame(AgentRun::FAILED, $stale->fresh()->status);
        $this->assertSame('stale', $stale->fresh()->end_code);
    }
}
