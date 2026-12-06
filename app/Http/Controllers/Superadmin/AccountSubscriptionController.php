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
        return $this->respond('Subscription fetched successfully.', $this->subscriptionOf($account));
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

        if ($subscription->state->awaitsFirstPayment()) {
            $subscription = $request->boolean('activate_without_payment')
                ? $this->subscriptions->activate($subscription, now(), $version, withoutPayment: true)
                : $this->subscriptions->choose($subscription, $version, $request->user());

            return $this->respond('Plan assigned.', $subscription, 201);
        }

        $this->changes->change($subscription, $version, $request->user(), downgradeNow: $request->input('apply') === 'now');

        return $this->respond('Plan assigned.', $subscription);
    }

    public function setCustomTerms(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $subscription = $this->subscriptions->setCustomTerms(
            $this->subscriptionOf($account),
            $request->safe()->only(['bands', 'included_credits']),
            $request->validated('reason'),
        );

        return $this->respond('Custom terms set.', $subscription);
    }

    public function clearCustomTerms(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $subscription = $this->subscriptions->clearCustomTerms($this->subscriptionOf($account), $request->validated('reason'));

        return $this->respond('Custom terms removed.', $subscription);
    }

    public function extendTrial(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $request->validate(['ends_at' => ['required']]);

        $subscription = $this->subscriptions->extendTrial(
            $this->subscriptionOf($account),
            Carbon::parse($request->validated('ends_at')),
            $request->validated('reason'),
        );

        return $this->respond('Trial extended.', $subscription);
    }

    public function updateTrialHotelLimit(SubscriptionChangeRequest $request, HotelGroup $account): JsonResponse
    {
        $request->validate(['limit' => ['required']]);

        $subscription = $this->subscriptions->setTrialHotelLimit(
            $this->subscriptionOf($account),
            (int) $request->validated('limit'),
            $request->validated('reason'),
        );

        return $this->respond('Trial hotel limit updated.', $subscription);
    }

    /** Give an account in grace more time (spec 036, FR-022). Later only, with a reason. */
    public function extendGrace(ExtendGraceRequest $request, HotelGroup $account, BillingStanding $standing): JsonResponse
    {
        $subscription = $standing->extendGrace(
            $this->subscriptionOf($account),
            Carbon::parse($request->validated('ends_at')),
            $request->validated('reason'),
        );

        return $this->respond('Grace period extended.', $subscription);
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
