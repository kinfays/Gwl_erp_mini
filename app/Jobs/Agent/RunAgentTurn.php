<?php

namespace App\Jobs\Agent;

use App\Models\AgentRun;
use App\Services\Agent\AgentOrchestrator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Works out one assistant answer (docs/24-agent-platform.md). The payload is the run id ONLY: no question, answer or figure
 * is ever queued. AgentOrchestrator::execute() re-asks AgentAccess at the start and before every step, so a job already
 * queued when the master or its module is switched off is marked cancelled and does nothing.
 */
class RunAgentTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $runId)
    {
        $this->timeout = max(30, (int) config('gwl.agent_run_timeout_seconds', 240) + 60);
    }

    public function handle(AgentOrchestrator $orchestrator): void
    {
        $orchestrator->execute($this->runId);
    }

    public function failed(?Throwable $exception): void
    {
        AgentRun::query()->whereKey($this->runId)->whereIn('status', AgentRun::WORKING)
            ->update(['status' => AgentRun::FAILED, 'end_code' => 'job_failed', 'finished_at' => now()]);
    }
}
