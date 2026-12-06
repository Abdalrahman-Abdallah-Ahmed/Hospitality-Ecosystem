<?php

namespace App\Http\Middleware;

use App\Enums\SubscriptionState;
use App\Models\Hotel;
use App\Models\Subscription;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A read-only account (expired, or billing-suspended by spec 036) can read but
 * not write (spec 034, R2). Runs
 * on the tenant group after not_suspended and before route-model binding, so a
 * refused write learns nothing about whether its record exists.
 *
 * Reads always pass. A route that must keep working while read-only opts out
 * with withoutMiddleware('subscription_active') and is listed in
 * SubscriptionRouteInventoryTest.
 */
class EnsureSubscriptionActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || TenantContext::hotelIds() === null) {
            return $next($request);
        }

        $state = Subscription::query()
            ->whereIn('hotel_group_id', Hotel::query()->whereKey(TenantContext::currentHotelId())->select('hotel_group_id'))
            ->readOnly()
            ->value('state');

        if ($state !== null) {
            $state = $state instanceof SubscriptionState ? $state : SubscriptionState::from($state);
            $reason = $state->readOnlyReason();

            return apiResponse(__("billing.{$reason}"), 402, [
                'reason' => $reason,
                'state' => $state->value,
            ]);
        }

        return $next($request);
    }
}
