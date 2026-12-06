<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message of an assistant conversation (docs/24-agent-platform.md): the person's text, or the assistant's text with the
 * tool calls it made (name and arguments only, never a tool result).
 */
class AgentMessage extends Model
{
    public const USER = 'user';

    public const ASSISTANT = 'assistant';

    protected $fillable = ['conversation_id', 'role', 'body', 'tool_calls'];

    protected $casts = [
        'tool_calls' => 'array',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }
}
