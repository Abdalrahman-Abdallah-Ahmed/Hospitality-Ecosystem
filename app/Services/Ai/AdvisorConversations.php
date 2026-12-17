<?php

namespace App\Services\Ai;

use App\Enums\ConversationChannel;
use App\Models\AdvisorConversation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

/**
 * The admin's dashboard chats with the Advisor (spec 043).
 *
 * The one place that decides which conversations an admin can name: their own,
 * in the hotel the request works in, started from the dashboard and not
 * deleted. The list, rename, delete and the chat's ownership check all go
 * through it, so none of them can drift apart. The admin's WhatsApp
 * conversation, other admins', guests' and evaluation conversations are never
 * reached.
 */
class AdvisorConversations
{
    /**
     * @return Builder<AdvisorConversation>
     */
    public function for(User $admin): Builder
    {
        return AdvisorConversation::query()
            ->where('participant_type', Conversation::participantType($admin))
            ->where('participant_id', Conversation::participantKey($admin))
            // whereIn with no ids matches nothing; a plain where on a null hotel
            // would match every conversation that has none.
            ->whereIn('hotel_id', array_filter([$admin->hotel?->getKey()]))
            ->where('channel', ConversationChannel::WEB);
    }

    public function find(User $admin, string $id): ?AdvisorConversation
    {
        return $this->for($admin)->whereKey($id)->first();
    }

    /**
     * One page of what was said in a chat, the latest first by page and oldest
     * first within it. A page ends where `$before` (a message id) begins, so a
     * message arriving meanwhile never moves an older page.
     *
     * Only what the admin saw: their own messages, the advisor's replies, and a
     * turn put to them for confirmation. A row with only tool data, or a paused
     * row whose text was replaced by the question, has nothing else to read, and
     * a pause kept before the question was (or an oversized one refused behind
     * the scenes) was never shown.
     *
     * @return array{messages: Collection<int, ConversationMessage>, has_older: bool}
     */
    public function messages(AdvisorConversation $conversation, ?string $before, int $perPage): array
    {
        $question = AdvisorTurn::CONFIRMATION_META_KEY;

        // One row more than the page tells whether an older page exists.
        $rows = $conversation->messages()
            ->select(['id', 'role', 'content', 'meta', 'created_at'])
            ->where(fn ($readable) => $readable
                ->where(fn ($user) => $user->where('role', 'user')->whereRaw("trim(content) <> ''"))
                ->orWhere(fn ($reply) => $reply->where('role', 'assistant')->whereNull('approval_state')->whereRaw("trim(content) <> ''"))
                ->orWhere(fn ($asked) => $asked->where('role', 'assistant')->whereRaw('(meta::jsonb -> ?) is not null', [$question])))
            ->when($before, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($perPage + 1)
            ->get();

        return [
            'messages' => $rows->take($perPage)->reverse()->values(),
            'has_older' => $rows->count() > $perPage,
        ];
    }

    /**
     * A rename is not activity: it leaves `updated_at` alone, because that is
     * the history's order.
     */
    public function rename(AdvisorConversation $conversation, string $title): AdvisorConversation
    {
        AdvisorConversation::withoutTimestamps(fn () => $conversation->forceFill(['title' => $title])->save());

        return $conversation;
    }

    /**
     * The admin's chats, the most recently active first. The id breaks a tie so
     * paging never repeats or skips a chat.
     *
     * @return LengthAwarePaginator<int, AdvisorConversation>
     */
    public function list(User $admin, int $perPage): LengthAwarePaginator
    {
        return $this->for($admin)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
