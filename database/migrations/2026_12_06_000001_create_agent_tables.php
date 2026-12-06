<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agent platform (docs/24-agent-platform.md).
 *  - agent_switches: the runtime on/off switches, one row per scope (`global` = the master, or a module slug). Read by
 *    Services/Agent/AgentAccess only, from the database every time (never from config, never cached). A missing row is OFF,
 *    and the rows written here are OFF: nothing runs until a super_admin turns it on.
 *  - agent_conversations / agent_messages: one person's conversation with one module's assistant (owner only). Messages hold
 *    the person's text and the assistant's text, and for tool calls only the tool name and its arguments: never a tool
 *    result. Deleted after gwl.agent_retention_days by agent:prune, or by the owner.
 *  - agent_runs: one answer being worked out (the queued job carries only its id). Counters only: tool names, steps, token
 *    counts, duration, status, an end code. No prompt, answer, figure or name.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_switches')) {
            Schema::create('agent_switches', function (Blueprint $table) {
                $table->id();
                $table->string('scope', 40)->unique();
                $table->boolean('enabled')->default(false);
                $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('changed_at')->nullable();
                $table->string('reason', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('agent_conversations')) {
            Schema::create('agent_conversations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('module', 40);
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'module', 'last_message_at'], 'agent_conv_owner');
                $table->index('last_message_at', 'agent_conv_last');
            });
        }

        if (! Schema::hasTable('agent_messages')) {
            Schema::create('agent_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained('agent_conversations')->cascadeOnDelete();
                $table->string('role', 20); // user | assistant
                $table->text('body');
                // Tool calls of an assistant answer: [{name, arguments}] only, never a result.
                $table->json('tool_calls')->nullable();
                $table->timestamps();

                $table->index(['conversation_id', 'id'], 'agent_msg_conv');
            });
        }

        if (! Schema::hasTable('agent_runs')) {
            Schema::create('agent_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('conversation_id')->nullable()->constrained('agent_conversations')->nullOnDelete();
                $table->string('module', 40);
                $table->string('status', 20)->default('queued');
                $table->json('tool_names')->nullable();
                $table->unsignedSmallInteger('steps')->default(0);
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->unsignedInteger('duration_ms')->default(0);
                // Why a run stopped early, as a fixed code (switched_off, step_limit, timeout, refused, gateway_error...).
                $table->string('end_code', 40)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'module'], 'agent_runs_status');
                $table->index(['user_id', 'created_at'], 'agent_runs_user');
            });
        }

        $now = now();

        foreach (['global', 'commercial'] as $scope) {
            if (! DB::table('agent_switches')->where('scope', $scope)->exists()) {
                DB::table('agent_switches')->insert(['scope' => $scope, 'enabled' => false, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
        Schema::dropIfExists('agent_messages');
        Schema::dropIfExists('agent_conversations');
        Schema::dropIfExists('agent_switches');
    }
};
