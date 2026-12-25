<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The audit trail becomes the one activity log (spec 050): it also holds
     * what the AI did, how an action ended, and the names of who and what, so
     * an entry stays readable after either is deleted. An AI run or a refused
     * action has no record, so the subject becomes optional.
     */
    public function up(): void
    {
        Schema::table('event_log', function (Blueprint $table) {
            $table->string('subject_type')->nullable()->change();
            $table->uuid('subject_id')->nullable()->change();

            $table->string('subject_name')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('result', 16)->default('succeeded');   // App\Enums\EventResult

            $table->string('ai_category', 32)->nullable();        // App\Enums\AiActivityCategory
            $table->string('ai_agent', 32)->nullable();           // App\Enums\AiAgentName
            $table->string('ai_tool')->nullable();                // tool or job class basename
            $table->uuid('ai_run_id')->nullable();
            $table->string('conversation_id', 36)->nullable();    // package table, no FK
            $table->string('ai_trigger_kind', 32)->nullable();    // runs only
            $table->json('ai_usage')->nullable();                 // runs only; never cost

            $table->index(['hotel_id', 'occurred_at', 'id']);
            $table->index(['hotel_id', 'actor_type', 'actor_id', 'occurred_at']);
            $table->index(['hotel_id', 'subject_type', 'occurred_at']);
        });

        // The filter choices jump from tool to tool, which needs an index.
        DB::statement('CREATE INDEX event_log_hotel_ai_tool_index ON event_log (hotel_id, ai_tool) WHERE ai_tool IS NOT NULL');
        DB::statement('CREATE INDEX event_log_ai_run_id_index ON event_log (ai_run_id) WHERE ai_run_id IS NOT NULL');
        DB::statement('CREATE INDEX event_log_hotel_conversation_index ON event_log (hotel_id, conversation_id) WHERE conversation_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS event_log_hotel_ai_tool_index');
        DB::statement('DROP INDEX IF EXISTS event_log_ai_run_id_index');
        DB::statement('DROP INDEX IF EXISTS event_log_hotel_conversation_index');

        Schema::table('event_log', function (Blueprint $table) {
            $table->dropIndex(['hotel_id', 'occurred_at', 'id']);
            $table->dropIndex(['hotel_id', 'actor_type', 'actor_id', 'occurred_at']);
            $table->dropIndex(['hotel_id', 'subject_type', 'occurred_at']);

            $table->dropColumn([
                'subject_name', 'actor_name', 'result', 'ai_category', 'ai_agent', 'ai_tool',
                'ai_run_id', 'conversation_id', 'ai_trigger_kind', 'ai_usage',
            ]);
        });
    }
};
