<?php

namespace App\Services\Notifications;

use App\Enums\NotificationKind;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One notice per event, kind and user (spec 037, FR-011): a receipt is
 * inserted before the notice goes out, and only the users whose receipt is
 * new are notified. A retry, a reprocessed event or a second run of a
 * scheduled job then sends nothing.
 */
class NotificationReceipts
{
    /**
     * @param  iterable<User>  $users
     * @return Collection<int, User> the users not yet notified of this event
     */
    public function claim(NotificationKind $kind, string $subject, iterable $users): Collection
    {
        $users = collect($users)->unique(fn (User $user) => $user->getKey())->values();

        if ($users->isEmpty()) {
            return $users;
        }

        // One round trip: the rows that landed name the users to notify.
        $rows = $users->map(fn (User $user) => [(string) Str::uuid(), $kind->value, $subject, $user->getKey(), now()]);
        $claimed = collect(DB::select(
            'insert into notification_receipts (id, kind, subject, user_id, created_at) values '
            .$rows->map(fn () => '(?, ?, ?, ?, ?)')->implode(', ')
            .' on conflict (kind, subject, user_id) do nothing returning user_id',
            $rows->flatten()->all(),
        ))->pluck('user_id')->all();

        return $users->filter(fn (User $user) => in_array($user->getKey(), $claimed, true))->values();
    }
}
