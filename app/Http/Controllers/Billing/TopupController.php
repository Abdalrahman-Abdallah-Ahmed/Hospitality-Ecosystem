<?php

namespace App\Http\Controllers\Billing;

use App\Enums\PlanStatus;
use App\Exceptions\BillingRuleException;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Concerns\ResolvesSubscription;
use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\OrderResource;
use App\Http\Resources\Superadmin\Billing\TopupPackResource;
use App\Models\TopupPack;
use App\Services\Billing\Orders;
use App\Support\Audit\EventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Top-up packs (spec 035, US6). Admins see the packs; the owner of an active
 * account buys one as an order, and its credits are added once it is paid.
 */
class TopupController extends Controller
{
    use ResolvesSubscription;

    public function packs(Request $request): JsonResponse
    {
        $this->subscriptionOf($request, 'viewCredits');

        $packs = TopupPack::query()->where('status', PlanStatus::PUBLISHED)->orderBy('credits')->get();

        return apiResponse(__('Top-up packs fetched successfully.'), 200, TopupPackResource::collection($packs));
    }

    public function store(Request $request, Orders $orders): JsonResponse
    {
        $validated = $request->validate(['topup_pack_id' => ['required', 'uuid']]);
        $subscription = $this->subscriptionOf($request, 'change');

        // Top-ups add to a plan; they do not replace one (clarification 2026-12-02).
        // Allowed in grace too, so the hotels keep AI while a debt is open (spec 036).
        if (! $subscription->state->renews()) {
            throw new BillingRuleException(__('billing.subscription_not_active'), 409, 'subscription_not_active');
        }

        $pack = TopupPack::query()->where('status', PlanStatus::PUBLISHED)->find($validated['topup_pack_id'])
            ?? throw new DomainRuleException(__('billing.topup_unavailable'), 422);

        $order = $orders->forTopup($subscription, $pack, $request->user());

        if (! $order->wasRecentlyCreated) {
            return apiResponse(__('This top-up is already waiting for payment.'), 200, OrderResource::make($order));
        }

        EventLogger::recordPlatform('billing.credits_topup_ordered', $order, context: ['topup_pack_id' => $pack->id]);

        return apiResponse(__('Top-up ordered. Its credits are added once the order is paid.'), 201, OrderResource::make($order));
    }
}
