<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Subscription;
use Illuminate\Http\Request;

/**
 * The caller's account subscription, authorized for an ability (spec 034).
 * Not found when the caller has no account.
 */
trait ResolvesSubscription
{
    protected function subscriptionOf(Request $request, string $ability): Subscription
    {
        $subscription = $request->user()->account()?->subscription;
        abort_unless($subscription, 404);
        $this->authorize($ability, $subscription);

        return $subscription;
    }

    /**
     * The hotels whose per-hotel figures the caller may see (spec 035): null
     * for the owner, who reaches every hotel of the account.
     *
     * @return array<int, string>|null
     */
    protected function hotelReachOf(Request $request): ?array
    {
        $user = $request->user();

        return $user->isOwner() ? null : ($user->accessibleHotelIds() ?? []);
    }
}
