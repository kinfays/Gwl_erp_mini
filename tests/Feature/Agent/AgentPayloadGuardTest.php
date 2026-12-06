<?php

namespace Tests\Feature\Agent;

use App\Models\User;
use App\Services\Agent\AgentPayloadGuard;
use App\Services\Agent\Contracts\AgentTool;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\Agent\DummyAgentModule;
use Tests\TestCase;

/** AgentPayloadGuard: the structural protection that keeps personal data away from the model. */
class AgentPayloadGuardTest extends TestCase
{
    public function test_an_allowed_result_passes_unchanged(): void
    {
        $result = ['district' => 'Amasaman District', 'rows' => [['name' => 'Kpone', 'total_arrears' => 'GH¢ 1,234,567.00']]];

        $this->assertSame(['ok' => true, 'result' => $result, 'problems' => 0], $this->check($result));
    }

    public function test_a_field_off_the_allowlist_a_denied_key_and_personal_values_are_withheld_and_logged_as_counts(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event;
        });

        $cases = [
            ['district' => 'A', 'extra' => 'not allowed'],
            ['district' => 'A', 'rows' => [['name' => 'B', 'account_no' => 'x']]],
            ['district' => 'kofi.mensah@example.com'],
            ['district' => 'Call 024 123 4567'],
            ['district' => '+233 24 123 4567'],
            ['district' => 'Account 100000000001'],
            ['district' => ['nested' => 'array where a scalar is expected']],
        ];

        foreach ($cases as $case) {
            $checked = $this->check($case);
            $this->assertFalse($checked['ok'], json_encode($case));
            $this->assertNull($checked['result']);
        }

        $this->assertCount(count($cases), $logged);

        foreach ($logged as $event) {
            $this->assertSame('agent.payload_withheld', $event->message);
            $this->assertSame(['module', 'tool', 'problems'], array_keys($event->context));
        }
    }

    public function test_a_modules_sensitive_fields_are_denied_too(): void
    {
        $module = new class extends DummyAgentModule
        {
            public function sensitiveFields(): array
            {
                return ['name'];
            }
        };

        $this->assertFalse(app(AgentPayloadGuard::class)->check($module, $this->tool(), ['rows' => [['name' => 'B']]])['ok']);
    }

    private function check(array $result): array
    {
        return app(AgentPayloadGuard::class)->check(new DummyAgentModule, $this->tool(), $result);
    }

    private function tool(): AgentTool
    {
        return new class implements AgentTool
        {
            public function name(): string
            {
                return 'get_test';
            }

            public function description(): string
            {
                return '';
            }

            public function inputSchema(): array
            {
                return [];
            }

            public function rules(): array
            {
                return [];
            }

            public function allowedFields(): array
            {
                return ['district' => true, 'rows' => ['*' => ['name' => true, 'total_arrears' => true]]];
            }

            public function run(User $user, array $arguments): array
            {
                return [];
            }
        };
    }
}
