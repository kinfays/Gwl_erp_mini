<?php

namespace App\Services\Agent;

use App\Models\AgentConversation;
use App\Models\AgentFile;
use App\Models\AgentRun;
use App\Services\Agent\Reports\AgentReportService;

/**
 * What the agent platform keeps and for how long (docs/24-agent-platform.md, "Storage"): conversations and their messages
 * for gwl.agent_retention_days after their last message, run counters for the same period, and a run that never finished
 * (a worker died) is closed as failed. agent:prune calls it daily, whatever the switches and flags say, so turning the
 * assistant off never strands stored text.
 */
class AgentRetention
{
    public function __construct(protected AgentReportService $reports) {}

    /** @return array{conversations: int, runs: int, stale_runs: int, files: int} */
    public function prune(): array
    {
        $cutoff = now()->subDays(max(1, (int) config('gwl.agent_retention_days', 30)));
        $staleAfter = now()->subSeconds(max(60, (int) config('gwl.agent_run_timeout_seconds', 240) * 2 + 120));

        $stale = AgentRun::query()->whereIn('status', AgentRun::WORKING)->where('created_at', '<', $staleAfter)
            ->update(['status' => AgentRun::FAILED, 'end_code' => 'stale', 'finished_at' => now()]);

        $conversations = 0;

        AgentConversation::query()
            ->where(fn ($query) => $query->where('last_message_at', '<', $cutoff)
                ->orWhere(fn ($inner) => $inner->whereNull('last_message_at')->where('created_at', '<', $cutoff)))
            ->select('id')
            ->chunkById(500, function ($chunk) use (&$conversations) {
                // Messages go with their conversation (cascade); runs keep their counters with conversation_id NULL.
                // Report files go first: their rows AND the files on disk.
                $this->reports->forget(AgentFile::query()->whereIn('conversation_id', $chunk->pluck('id')));
                $conversations += AgentConversation::query()->whereKey($chunk->pluck('id'))->delete();
            });

        $runs = AgentRun::query()->whereNotIn('status', AgentRun::WORKING)->where('created_at', '<', $cutoff)->delete();

        // Report files past gwl.agent_file_ttl_minutes, and any file on disk that no row owns.
        $files = $this->reports->prune();

        return ['conversations' => $conversations, 'runs' => $runs, 'stale_runs' => $stale, 'files' => $files['expired'] + $files['orphans']];
    }
}
