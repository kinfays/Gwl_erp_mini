<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report file an assistant prepared (docs/24-agent-platform.md, Reports). Written only by Services/Agent/AgentReportService.
 * `spec` (the checked report spec, with the model's text) is encrypted; `preview` holds the outline, row counts and number
 * warnings only. The file itself lives on the private `local` disk, is downloaded once by its owner through a signed link and
 * is removed by agent:prune after gwl.agent_file_ttl_minutes.
 */
class AgentFile extends Model
{
    public const PREVIEW = 'preview';

    public const READY = 'ready';

    public const DOWNLOADED = 'downloaded';

    public const EXPIRED = 'expired';

    public const DISK = 'local';

    public const FOLDER = 'agent-files';

    protected $fillable = [
        'user_id', 'conversation_id', 'run_id', 'message_id', 'module', 'format', 'status', 'token', 'spec', 'preview', 'path',
        'size', 'expires_at', 'generated_at', 'consumed_at',
    ];

    protected $hidden = ['spec', 'token', 'path'];

    protected $casts = [
        'spec' => 'encrypted:array',
        'preview' => 'array',
        'expires_at' => 'datetime',
        'generated_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isDownloadable(): bool
    {
        return $this->status === self::READY && $this->consumed_at === null && ! $this->isExpired() && $this->path !== null;
    }
}
