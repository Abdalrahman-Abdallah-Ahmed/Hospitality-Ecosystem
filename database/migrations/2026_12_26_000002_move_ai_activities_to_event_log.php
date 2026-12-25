<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `ai_activities` goes: event_log holds what the AI did too (spec 050,
     * research R13). AI record changes already had an audit row, which is
     * stamped; only the entries with no such row are carried over. Plain SQL,
     * so it does not depend on models that no longer exist.
     */
    public function up(): void
    {
        // Nothing may write either table between the copy and the drop. Stop
        // the queue workers before deploying: old code still writes the table
        // this removes.
        DB::statement('LOCK TABLE ai_activities, event_log IN SHARE ROW EXCLUSIVE MODE');

        // Audit rows the AI wrote, from the facts their context already holds.
        // An odd value in old context must neither stop the migration nor
        // break the log that casts it.
        DB::statement(<<<'SQL'
            UPDATE event_log SET
                ai_category = 'data_change',
                ai_agent = CASE WHEN context::jsonb->'ai'->>'agent' IN (
                        'concierge', 'admin_advisor', 'recommendation', 'insights', 'turn_signal', 'document_vision', 'guest_memory', 'knowledge'
                    ) THEN context::jsonb->'ai'->>'agent' ELSE 'unattributed' END,
                ai_tool = context::jsonb->'ai'->>'tool',
                ai_run_id = CASE WHEN context::jsonb->'ai'->>'run_id' ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
                    THEN (context::jsonb->'ai'->>'run_id')::uuid END,
                conversation_id = context::jsonb->'ai'->>'conversation_id'
            WHERE actor_kind = 'ai_agent' AND ai_category IS NULL
        SQL);

        // A run's conversation was sometimes learnt late, after its rows.
        DB::statement(<<<'SQL'
            UPDATE event_log SET conversation_id = a.conversation_id
            FROM ai_activities a
            WHERE a.category = 'ai_run' AND event_log.ai_run_id = a.ai_run_id
                AND event_log.ai_category IS NOT NULL AND event_log.conversation_id IS NULL
        SQL);

        // A succeeded change is already listed by its audit row: same hotel,
        // record and action, in the same run (or, with no run, within 5 s).
        DB::statement(<<<'SQL'
            INSERT INTO event_log (
                id, hotel_id, event_type, subject_type, subject_id, actor_type, actor_id, actor_kind, actor_name,
                result, reason, ai_category, ai_agent, ai_tool, ai_run_id, conversation_id, ai_trigger_kind, ai_usage,
                context, evidence_level, occurred_at, created_at, updated_at
            )
            SELECT
                a.id, a.hotel_id, a.action, a.target_type, a.target_id, a.acted_for_type, a.acted_for_id, 'ai_agent',
                CASE a.acted_for_type
                    WHEN 'App\Models\User' THEN (SELECT LEFT(name, 255) FROM users WHERE users.id = a.acted_for_id)
                    WHEN 'App\Models\Guest' THEN (SELECT LEFT(NULLIF(TRIM(CONCAT_WS(' ', first_name, last_name)), ''), 255) FROM guests WHERE guests.id = a.acted_for_id)
                END,
                a.result, a.reason, a.category, a.agent, a.tool, a.ai_run_id, a.conversation_id, a.trigger_kind, a.usage,
                json_build_object('ai', json_strip_nulls(json_build_object(
                    'agent', a.agent, 'tool', a.tool, 'conversation_id', a.conversation_id, 'run_id', a.ai_run_id
                ))),
                'L1', a.occurred_at, a.created_at, a.created_at
            FROM ai_activities a
            WHERE NOT (
                a.category = 'data_change' AND a.result = 'succeeded' AND EXISTS (
                    SELECT 1 FROM event_log e
                    WHERE e.hotel_id IS NOT DISTINCT FROM a.hotel_id
                        AND e.subject_type = a.target_type AND e.subject_id = a.target_id AND e.event_type = a.action
                        AND e.actor_kind = 'ai_agent'
                        AND CASE
                            WHEN a.ai_run_id IS NOT NULL THEN e.ai_run_id = a.ai_run_id
                            ELSE ABS(EXTRACT(EPOCH FROM (e.occurred_at - a.occurred_at))) <= 5
                        END
                )
            )
        SQL);

        Schema::drop('ai_activities');
    }

    /**
     * The empty table only: the rows stay in the log.
     */
    public function down(): void
    {
        Schema::create('ai_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hotel_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('ai_run_id')->nullable();
            $table->string('category');
            $table->string('agent');
            $table->string('tool')->nullable();
            $table->string('action');
            $table->string('result');
            $table->string('reason', 255)->nullable();
            $table->nullableUuidMorphs('target');
            $table->unsignedSmallInteger('changes_count')->default(0);
            $table->string('conversation_id', 36)->nullable();
            $table->nullableUuidMorphs('acted_for');
            $table->string('trigger_kind')->nullable();
            $table->json('usage')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['hotel_id', 'occurred_at']);
            $table->index(['hotel_id', 'category', 'occurred_at']);
            $table->index(['hotel_id', 'conversation_id']);
            $table->index('ai_run_id');
        });
    }
};
