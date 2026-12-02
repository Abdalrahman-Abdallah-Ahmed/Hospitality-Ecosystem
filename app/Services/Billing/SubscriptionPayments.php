<?php

namespace App\Services\Billing;

use App\Enums\OrderKind;
use App\Exceptions\DomainRuleException;
use App\Models\Order;
use App\Models\Subscription;
use App\Support\Audit\EventLogger;
use Illuminate\Support\Facades\DB;

/**
 * The one way an order becomes paid (spec 034, R4). A super admin calls it by
 * hand today; the payment gateway (SPEC-112) will call it from its webhook.
 * Paying the pending first order of a trial or expired account activates it.
 *
 * Idempotent, because gateways resend webhooks: the same order with the same
 * reference again changes nothing.
 */
class SubscriptionPayments
{
    public function __construct(private readonly Subscriptions $subscriptions) {}

    public function confirmPaid(Order $order, string $reference): Order
    {
        return DB::transaction(function () use ($order, $reference) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->paid_at !== null) {
                if ($order->payment_reference === $reference) {
                    return $order;
                }

                throw new DomainRuleException(__('billing.already_paid'), 409);
            }

            if ($order->kind === OrderKind::ADJUSTMENT || $order->isVoided()) {
                throw new DomainRuleException(__('billing.voided'), 409);
            }

            $order->forceFill(['paid_at' => now(), 'payment_reference' => $reference])->save();
            EventLogger::recordPlatform('billing.order_paid', $order, context: ['reference' => $reference]);

            $subscription = Subscription::query()->findOrFail($order->subscription_id);

            if ($order->kind === OrderKind::FIRST_PERIOD && $subscription->pending_order_id === $order->id) {
                $this->subscriptions->activate($subscription, $order->paid_at);
            }

            return $order;
        });
    }
}
