<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\Billing\AssignPlanRequest;
use App\Http\Requests\Superadmin\Billing\ExtendGraceRequest;
use App\Http\Requests\Superadmin\Billing\SubscriptionChangeRequest;
use App\Http\Resources\Superadmin\Billing\SubscriptionResource;
use App\Models\HotelGroup;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Services\Billing\BillingStanding;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * A super admin's view and changes of one account's subscription (spec 034,
 * US7). The route file's super_admin guard is the authorization.
 */
class AccountSubscriptionController extends Controller
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly PlanChanges $changes,
    ) {}

    public function show(HotelGroup $account): JsonResponse
    {
        return $this->respond(__('Subscription fetched successfully.'), $this->subscriptionOf($account));
    }

    /**
     * Assign or override a plan. From trial or expired it is a pending choice
     * like the owner's, unless activated without payment (a manually invoiced
     * deal). On an active subscription it applies like an owner's change, or
     * now when `apply` is `now`.
     */
    public function assignPlan(AssignPlanRequest $request, HotelGroup $account): JsonResponse
    {
        $subscription = $this->subscriptionOf($account);
        $version = PlanVersion::findOrFail($request->validated('plan_version_id'));
        abort_unless($version->isPublished(), 422, __('billing.plan_unavailable'));

        // The Free plan (spec 044) is never sold or activated like a paid one:
        // the account moves to it now, or a paid one at its period end.
        if ($version->plan->is_free_fallback) {
            return $this->respond(__('Plan assigned.'), $this->subscriptions->switchToFree($subscription, $version, 'super_admin'));
        }

        if ($subscription->state->awaitsFirstPayment()) {
            $subscription = $request->boolean('activate_without_payment')
                ? $this->subscriptions->activate($subscription, now(), $version, withoutPayment: true)
                : $this->subscriptions->choose($subscription, $version, $request->user());

            return $this->respond(__('Plan assigned.'), $subscription, 201);
        }

        $this->changes->change($subscription, $version, $request->user(), downgradeNow: $request->input('apply') === 'now');

        return $this->respond(__('Plan assigned.'), $subscription);
    }

    public function setCustomTerms(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $subscription = $this->subscriptions->setCustomTerms(
            $this->subscriptionOf($account),
            $request->safe()->only(['price_minor', 'included_credits', 'max_hotels', 'max_rooms_per_hotel']),
            $request->validated('reason'),
        );

        return $this->respond(__('Custom terms set.'), $subscription);
    }

    public function clearCustomTerms(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $subscription = $this->subscriptions->clearCustomTerms($this->subscriptionOf($account), $request->validated('reason'));

        return $this->respond(__('Custom terms removed.'), $subscription);
    }

    public function extendTrial(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $request->validate(['ends_at' => ['required']]);

        $subscription = $this->subscriptions->extendTrial(
            $this->subscriptionOf($account),
            Carbon::parse($request->validated('ends_at')),
            $request->validated('reason'),
        );

        return $this->respond(__('Trial extended.'), $subscription);
    }

    public function updateTrialHotelLimit(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        // Since spec 044 the trial's room limit too: `room_limit`, null lifting it.
        $request->validate([
            'limit' => [Rule::requiredIf(! $request->exists('room_limit'))],
            'room_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $subscription = $this->subscriptionOf($account);

        if ($request->has('limit')) {
            $subscription = $this->subscriptions->setTrialHotelLimit($subscription, (int) $request->validated('limit'), $request->validated('reason'));
        }

        if ($request->exists('room_limit')) {
            $roomLimit = $request->input('room_limit');
            $subscription = $this->subscriptions->setTrialRoomLimit($subscription, $roomLimit === null ? null : (int) $roomLimit, $request->validated('reason'));
        }

        return $this->respond(__('Trial limits updated.'), $subscription);
    }

    /** Give an account in grace more time (spec 036, FR-022). Later only, with a reason. */
    public function extendGrace(ExtendGraceRequest $request, HotelGroup $account, BillingStanding $standing): JsonResponse
    {
        $subscription = $standing->extendGrace(
            $this->subscriptionOf($account),
            Carbon::parse($request->validated('ends_at')),
            $request->validated('reason'),
        );

        return $this->respond(__('Grace period extended.'), $subscription);
    }

    private function subscriptionOf(HotelGroup $account): Subscription
    {
        return $account->subscription ?? $this->subscriptions->startTrial($account);
    }

    private function respond(string $message, Subscription $subscription, int $code = 200): JsonResponse
    {
        return apiResponse($message, $code, SubscriptionResource::make($subscription->fresh(Subscription::DETAIL)));
    }
}
