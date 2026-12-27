<?php

namespace App\Http\Controllers\Billing;

use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\ChoosePlanRequest;
use App\Http\Requests\Billing\PlanIndexRequest;
use App\Http\Resources\Billing\OrderResource;
use App\Http\Resources\Billing\PlanResource;
use App\Http\Resources\Billing\SubscriptionResource;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\Subscriptions;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The caller's account subscription (spec 034). The owner chooses, changes,
 * cancels and resumes; admins who reach the whole account view.
 */
class SubscriptionController extends Controller
{
    use ResolvesSubscription;

    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly PlanChanges $changes,
        private readonly PlanCatalogue $catalogue,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'view');

        return apiResponse(__('Subscription fetched successfully.'), 200, $this->resource($subscription));
    }

    public function plans(PlanIndexRequest $request): JsonResponse
    {
        $this->subscriptionOf($request, 'view');

        $plans = GenericQuery::apply(Plan::query()->offered()->with('currentVersion')->orderBy('name'), $request);

        return apiResponse(__('Plans fetched successfully.'), 200, PlanResource::collection($plans));
    }

    public function choose(ChoosePlanRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'change');
        $this->refuseCustomTerms($subscription);

        $version = Plan::query()->offered()->find($request->validated('plan_id'))?->currentVersion
            ?? throw new DomainRuleException(__('billing.plan_unavailable'), 422);
        $this->catalogue->assertOffered($version);

        if ($version->plan->is_free_fallback) {
            return $this->chooseFree($subscription, $version);
        }

        if ($subscription->state->awaitsFirstPayment()) {
            // An account that ended unpaid settles first (spec 036, FR-019a).
            if ($overdue = $subscription->overdueTotals()) {
                throw new BillingRuleException(__('billing.overdue_orders'), 409, 'overdue_orders', ['overdue' => $overdue]);
            }

            $subscription = $this->subscriptions->choose($subscription, $version, $request->user());

            return apiResponse(__('Plan chosen. It starts once the first order is paid.'), 201, $this->resource($subscription));
        }

        if ($subscription->cancel_at_period_end) {
            throw new DomainRuleException(__('billing.resume_first'), 422);
        }

        if ($subscription->plan_version_id === $version->id) {
            throw new DomainRuleException(__('billing.same_plan'), 422);
        }

        [$outcome, $order] = $this->changes->change($subscription, $version, $request->user());

        $body = $this->resource($subscription)->resolve();

        return $outcome === 'upgraded'
            ? apiResponse(__('Plan upgraded.'), 200, [...$body, 'order' => OrderResource::make($order->load('lines'))->resolve()])
            : apiResponse(__('Plan change scheduled for the next renewal.'), 202, $body);
    }

    /**
     * Choosing the Free plan (spec 044): it starts by itself after a trial; a
     * paid plan moves to it at the end of the period already paid; an ended
     * subscription with nothing overdue moves now. Never over its limits.
     */
    private function chooseFree(Subscription $subscription, PlanVersion $version): JsonResponse
    {
        match ($subscription->state) {
            SubscriptionState::TRIAL => throw new BillingRuleException(__('billing.free_starts_after_trial'), 422, 'free_starts_after_trial'),
            SubscriptionState::FREE => throw new DomainRuleException(__('billing.same_plan'), 422),
            default => null,
        };

        if ($subscription->cancel_at_period_end) {
            throw new DomainRuleException(__('billing.resume_first'), 422);
        }

        // An account that ended unpaid settles first (spec 036, FR-019a).
        if ($subscription->state === SubscriptionState::EXPIRED && $overdue = $subscription->overdueTotals()) {
            throw new BillingRuleException(__('billing.overdue_orders'), 409, 'overdue_orders', ['overdue' => $overdue]);
        }

        $subscription = $this->subscriptions->switchToFree($subscription, $version, 'owner_downgrade');

        return $subscription->state === SubscriptionState::FREE
            ? apiResponse(__('Moved to the Free plan.'), 200, $this->resource($subscription))
            : apiResponse(__('billing.moves_to_free'), 202, $this->resource($subscription));
    }

    public function cancelScheduledChange(Request $request): JsonResponse
    {
        $subscription = $this->subscriptionOf($request, 'change');
        $this->refuseCustomTerms($subscription);

        $this->changes->cancelScheduled($subscription);

        return apiResponse(__('Scheduled plan change cancelled.'), 200, $this->resource($subscription));
    }

    public function cancel(Request $request): JsonResponse
    {
        $subscription = $this->subscriptions->cancel($this->subscriptionOf($request, 'change'));

        return apiResponse(__('Subscription cancelled. It stays active until the period ends.'), 200, $this->resource($subscription));
    }

    public function resume(Request $request): JsonResponse
    {
        $subscription = $this->subscriptions->resume($this->subscriptionOf($request, 'change'));

        return apiResponse(__('Subscription resumed.'), 200, $this->resource($subscription));
    }

    private function refuseCustomTerms(Subscription $subscription): void
    {
        if ($subscription->has_custom_terms) {
            throw new BillingRuleException(__('billing.custom_terms'), 409, 'custom_terms');
        }
    }

    private function resource(Subscription $subscription): SubscriptionResource
    {
        return SubscriptionResource::make($subscription->fresh(Subscription::DETAIL));
    }
}
