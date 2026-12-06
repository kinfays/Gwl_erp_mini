<?php

namespace App\Console\Commands\Agent;

use App\Services\Agent\AgentRetention;
use Illuminate\Console\Command;

/**
 * Agent platform retention (docs/24-agent-platform.md): conversations, messages and run counters older than
 * gwl.agent_retention_days, and runs a dead worker left unfinished. Scheduled daily WHATEVER the flags and switches say
 * (needs the scheduler), so switching the assistant off never strands stored text.
 */
class PruneAgentData extends Command
{
    protected $signature = 'agent:prune';

    protected $description = 'Delete assistant conversations and run counters past the retention period';

    public function handle(AgentRetention $retention): int
    {
        $result = $retention->prune();

        $this->info(sprintf(
            'Deleted %d conversations and %d run records; closed %d unfinished runs; removed %d report files.',
            $result['conversations'],
            $result['runs'],
            $result['stale_runs'],
            $result['files'],
        ));

        return self::SUCCESS;
    }
}
