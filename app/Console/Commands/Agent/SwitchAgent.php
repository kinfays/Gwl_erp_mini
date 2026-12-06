<?php

namespace App\Console\Commands\Agent;

use App\Models\AgentSwitch;
use App\Services\Agent\AgentAccess;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * The emergency switch (docs/24-agent-platform.md): turns the master switch, or one module's with --module, on or off from the
 * server's command line, with no user. It works whatever the deploy flags say. AgentAccess::setSwitch() writes the audit row
 * (actor "command") and cancels unfinished runs when switching off.
 */
class SwitchAgent extends Command
{
    protected $signature = 'agent:switch {state : on or off} {--module= : a module slug (default: the master switch)} {--reason= : why, kept on the switch and in the audit row}';

    protected $description = 'Switch the assistant on or off for everyone (master switch) or for one module';

    public function handle(AgentAccess $access): int
    {
        $state = strtolower((string) $this->argument('state'));

        if (! in_array($state, ['on', 'off'], true)) {
            $this->error('The state must be "on" or "off".');

            return self::INVALID;
        }

        $scope = (string) ($this->option('module') ?: AgentSwitch::GLOBAL);

        try {
            $access->setSwitch($scope, $state === 'on', null, $this->option('reason'));
        } catch (ValidationException $exception) {
            $this->error($exception->validator->errors()->first());

            return self::FAILURE;
        }

        $this->info(($scope === AgentSwitch::GLOBAL ? 'The master switch' : 'The '.$scope.' assistant').' is now '.$state.'.');

        if ($state === 'on' && ! $access->platformDeployed()) {
            $this->warn('GWL_AGENT_ENABLED is off on this server, so no assistant runs until it is turned on.');
        }

        return self::SUCCESS;
    }
}
