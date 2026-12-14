<?php

namespace App\Ai\Agents\Concerns;

use App\Ai\Guardrails\GuardedAgent;
use App\Ai\Guardrails\InjectionScreen;
use App\Ai\Guardrails\MessageFrame;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\UserMessage;

/**
 * RemembersConversations, but the remembered history always starts at a
 * message from the person.
 *
 * The history is the last N stored messages, and N can cut into the middle
 * of a turn, so it may start with the assistant's tool call or its result.
 * Gemini rejects a history whose first turn is a tool call ("function call
 * turn comes immediately after a user turn"), failing the whole message. The
 * leading partial turn is dropped instead: the model loses one half-turn of
 * old context, never the conversation.
 *
 * For a guarded agent, an earlier message shaped like instructions is
 * replayed framed as the person's words, as it was when it was sent: the
 * stored text is the person's own, so it is framed again here (spec 042,
 * FR-008).
 */
trait RemembersWholeTurns
{
    use RemembersConversations {
        messages as private latestStoredMessages;
    }

    /**
     * @return array<int, Message>
     */
    public function messages(): iterable
    {
        return collect($this->latestStoredMessages())
            ->skipUntil(fn (Message $message) => $message->role === MessageRole::User)
            ->map(fn (Message $message) => $this->framedIfNeeded($message))
            ->values()
            ->all();
    }

    private function framedIfNeeded(Message $message): Message
    {
        if (! $this instanceof GuardedAgent || $message->role !== MessageRole::User
            || trim((string) $message->content) === ''
            || ! InjectionScreen::screen((string) $message->content)->needsFrame()) {
            return $message;
        }

        $framed = MessageFrame::wrap((string) $message->content, $this->guardProfile()->messageTag());

        return $message instanceof UserMessage ? new UserMessage($framed, $message->attachments) : new Message(MessageRole::User, $framed);
    }
}
