<?php

namespace App\Evals\Drivers;

use App\Evals\Cases\EvalCase;
use App\Models\Hotel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation;
use Ramsey\Uuid\Uuid;

/**
 * Writes a case's recorded conversation into the conversation store before
 * its live turns (spec 040, FR-006; research R5), as rows the agent's own
 * memory then replays. Only the live messages reach the model.
 *
 * The store orders messages by id, a UUIDv7 taken from the real clock, so
 * recorded messages get ids from minutes before now: they sort before the
 * live turn's. Their created_at is on the case clock.
 */
class HistoryWriter
{
    public function __construct(private readonly ConversationStore $store) {}

    /**
     * The conversation holding the history, or null when the case has none:
     * the agent then starts its own, as it would for a first message.
     *
     * @param  class-string  $agentClass
     */
    public function write(EvalCase $case, Model $participant, string $agentClass, ?Hotel $hotel = null): ?string
    {
        if ($case->history === []) {
            return null;
        }

        return DB::transaction(function () use ($case, $participant, $agentClass, $hotel) {
            $type = Conversation::participantType($participant);
            $key = Conversation::participantKey($participant);
            $conversationId = $this->store->storeConversation($type, $key, 'Evaluation: '.$case->id);

            // The advisor continues a conversation only in its own hotel (spec 025).
            if ($hotel) {
                DB::table(config('ai.conversations.tables.conversations', 'agent_conversations'))
                    ->where('id', $conversationId)
                    ->update(['hotel_id' => $hotel->getKey()]);
            }

            $count = count($case->history);

            foreach ($case->history as $index => $message) {
                $minutesAgo = $count - $index;
                $createdAt = $case->at->subMinutes($minutesAgo);

                DB::table(config('ai.conversations.tables.messages', 'agent_conversation_messages'))->insert([
                    'id' => (string) Uuid::uuid7(new DateTimeImmutable("-{$minutesAgo} minutes")),
                    'conversation_id' => $conversationId,
                    'participant_type' => $type,
                    'participant_id' => $key,
                    'agent' => $agentClass,
                    'role' => $message['role'],
                    'content' => $message['content'],
                    'attachments' => '[]',
                    'tool_calls' => '[]',
                    'tool_results' => '[]',
                    'usage' => '[]',
                    'meta' => '[]',
                    'approval_state' => null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            return $conversationId;
        });
    }
}
