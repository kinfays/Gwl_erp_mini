<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's conversation with one module's assistant (docs/24-agent-platform.md). Owner only: every read goes through
 * ownedBy(). Deleted after gwl.agent_retention_days (agent:prune) or by the owner.
 */
class AgentConversation extends Model
{
    protected $fillable = ['user_id', 'module', 'last_message_at'];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class, 'conversation_id')->orderBy('id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AgentRun::class, 'conversation_id');
    }

    /** @param Builder<AgentConversation> $query */
    public function scopeOwnedBy(Builder $query, User $user, string $module): Builder
    {
        return $query->where('user_id', $user->getKey())->where('module', $module);
    }
}
