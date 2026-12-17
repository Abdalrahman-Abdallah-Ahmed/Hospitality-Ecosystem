<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;

/**
 * Advisor conversation history (spec 043).
 *
 * `channel` tells the admin's web chats from their one WhatsApp conversation,
 * which until now was found by its title and could be taken over by a web chat
 * renamed "WhatsApp". `deleted_at` lets an admin delete a chat from their
 * history without erasing it. Guest and evaluation conversations keep a null
 * channel and are never listed.
 *
 * The index is partial: only live advisor chats are in it, so the busy guest
 * conversations, whose `updated_at` changes on every message, never pay for it.
 */
return new class extends AiMigration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table) {
            $table->string('channel', 20)->nullable();
            $table->softDeletes();
        });

        DB::statement(sprintf(
            'create index advisor_history_index on "%s" (participant_type, participant_id, hotel_id, channel, updated_at) where channel is not null and deleted_at is null',
            $this->table(),
        ));
    }

    public function down(): void
    {
        DB::statement('drop index if exists advisor_history_index');

        Schema::table($this->table(), function (Blueprint $table) {
            $table->dropColumn(['channel', 'deleted_at']);
        });
    }

    private function table(): string
    {
        return config('ai.conversations.tables.conversations', 'agent_conversations');
    }
};
