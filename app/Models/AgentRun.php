<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer being worked out by an assistant (docs/24-agent-platform.md). The queued job carries only its id. Counters
 * only: no prompt, answer, figure or name is ever stored here.
 */
class AgentRun extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Ended by a limit (steps, time, size): the person is told so plainly. */
    public const LIMITED = 'limited';

    public const WORKING = [self::QUEUED, self::RUNNING];

    protected $fillable = [
        'user_id', 'conversation_id', 'module', 'status', 'tool_names', 'steps', 'input_tokens', 'output_tokens',
        'duration_ms', 'end_code', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'tool_names' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }

    public function isWorking(): bool
    {
        return in_array($this->status, self::WORKING, true);
    }
}
