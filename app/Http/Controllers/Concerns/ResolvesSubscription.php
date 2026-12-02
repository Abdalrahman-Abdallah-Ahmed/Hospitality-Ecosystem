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
}
