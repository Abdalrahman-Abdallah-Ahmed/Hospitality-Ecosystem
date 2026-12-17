<?php

namespace App\Policies;

use App\Models\AdvisorConversation;
use App\Models\User;
use Laravel\Ai\Models\Conversation;

/**
 * An admin's advisor chat history (spec 043). Admin-only like the Advisor
 * itself, so there is no permission case. A conversation is its admin's alone,
 * in the hotel the request works in: not another admin's, and no bypass for a
 * super admin, whose own token never reaches these routes.
 */
class AdvisorConversationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, AdvisorConversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    public function update(User $user, AdvisorConversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    public function delete(User $user, AdvisorConversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    public function restore(User $user, AdvisorConversation $conversation): bool
    {
        return false;
    }

    public function forceDelete(User $user, AdvisorConversation $conversation): bool
    {
        return false;
    }

    private function owns(User $user, AdvisorConversation $conversation): bool
    {
        return $user->isAdmin()
            && $user->hotel !== null
            && $conversation->hotel_id === $user->hotel->id
            && $conversation->participant_type === Conversation::participantType($user)
            && (string) $conversation->participant_id === (string) Conversation::participantKey($user);
    }
}
