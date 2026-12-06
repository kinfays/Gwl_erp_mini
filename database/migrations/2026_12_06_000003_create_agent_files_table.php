<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent platform, reports (docs/24-agent-platform.md, Reports). One row per report file an assistant prepared:
 *  - `preview`: the model called prepare_report; the checked spec (title, sections, the model's text, slot names and their
 *    arguments) is kept ENCRYPTED in `spec`, and `preview` holds only the outline, row counts and number warnings shown on the
 *    screen. No figure of a slot and no customer row is stored: slots are resolved again, for the person, when the file is made.
 *  - `ready`: the owner pressed "Create file"; the file is on the private `local` disk under a random name (`path`).
 *  - `downloaded`: the one download happened; the file is deleted from the disk at once.
 *  - `expired`: agent:prune removed the file after gwl.agent_file_ttl_minutes.
 * Owner only; deleted with the conversation (the owner, or agent:prune after gwl.agent_retention_days).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_files')) {
            return;
        }

        Schema::create('agent_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('agent_conversations')->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('agent_runs')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('agent_messages')->nullOnDelete();
            $table->string('module', 40);
            $table->string('format', 10);
            $table->string('status', 20)->default('preview');
            $table->string('token', 64)->unique();
            $table->text('spec');
            $table->json('preview')->nullable();
            $table->string('path', 255)->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'agent_files_status');
            $table->index(['user_id', 'conversation_id'], 'agent_files_owner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_files');
    }
};
