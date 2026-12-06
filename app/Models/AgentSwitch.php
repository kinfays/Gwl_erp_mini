<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One runtime on/off switch of the agent platform (docs/24-agent-platform.md): `global` (the master) or a module slug.
 * Written ONLY by Services/Agent/AgentAccess::setSwitch() and read ONLY by AgentAccess. A missing row is off.
 */
class AgentSwitch extends Model
{
    public const GLOBAL = 'global';

    protected $fillable = ['scope', 'enabled', 'changed_by_user_id', 'changed_at', 'reason'];

    protected $casts = [
        'enabled' => 'boolean',
        'changed_at' => 'datetime',
    ];

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
