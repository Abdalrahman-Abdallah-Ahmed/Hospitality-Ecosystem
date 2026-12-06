<?php

namespace App\Services\Billing;

use App\Enums\CreditGrantSource;
use App\Enums\OrderKind;
use App\Exceptions\Billing\OrderNotPayable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Subscription;
use App\Notifications\PaymentNotification;
use App\Services\Billing\Gateway\PaymentDetails;
use App\Support\Audit\EventLogger;
use App\Support\Billing\AccountRecipients;
use Illuminate\Support\Facades\DB;

/**
 * The one way an order becomes paid (spec 034, R4; spec 036, R3), whoever paid
 * it: the gateway's webhook, the owner's saved method, or a super admin by
 * hand. In one transaction it records the payment, activates a pending first
 * order, grants a paid top-up, and lifts grace or billing suspension once
 * nothing is overdue.
 *
 * Idempotent, because gateways resend webhooks: the same order with the same
 * reference again changes nothing.
 */
class SubscriptionPayments
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly CreditLedger $ledger,
        private readonly BillingStanding $standing,
    ) {}

    public function confirmPaid(Order $order, string $reference, PaymentDetails $details): Order
    {
        return DB::transaction(function () use ($order, $reference, $details) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->paid_at !== null) {
                if ($order->payment_reference === $reference) {
                    return $order;
                }

                throw OrderNotPayable::alreadyPaid();
            }

            if (! $order->kind->isPayable() || $order->isVoided()) {
                throw OrderNotPayable::voided();
            }

            $order->forceFill(['paid_at' => now(), 'payment_reference' => $reference])->save();
            $this->recordPayment($order, $reference, $details);
            EventLogger::recordPlatform('billing.order_paid', $order, context: ['reference' => $reference]);

            $subscription = Subscription::query()->findOrFail($order->subscription_id);

            if ($order->kind === OrderKind::FIRST_PERIOD && $subscription->pending_order_id === $order->id) {
                $this->subscriptions->activate($subscription, $order->paid_at);
            }

            // A paid top-up adds its credits, once (spec 035, FR-026).
            if ($order->kind === OrderKind::TOPUP) {
                $this->ledger->grant(
                    $order->hotel_group_id,
                    CreditGrantSource::TOPUP,
                    (int) $order->topup_terms['credits'],
                    $order->paid_at->copy()->addMonths((int) $order->topup_terms['validity_months']),
                    'topup:'.$order->id,
                    origin: $order,
                    at: $order->paid_at,
                );
            }

            // Nothing overdue any more: grace or billing suspension lifts now (FR-020).
            $this->standing->settle($subscription, 'payment');

            AccountRecipients::owner($order->hotel_group_id)?->notify(
                new PaymentNotification(PaymentNotification::RECEIVED, $order->hotel_group_id, $order->id, (int) $order->total_minor, $order->currency),
            );

            return $order;
        });
    }

    private function recordPayment(Order $order, string $reference, PaymentDetails $details): Payment
    {
        return Payment::create([
            'hotel_group_id' => $order->hotel_group_id,
            'order_id' => $order->id,
            'method' => $details->method,
            'provider' => $details->provider,
            'reference' => $reference,
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'received_at' => $details->receivedAt,
            'payment_attempt_id' => $details->attempt?->id,
            'recorded_by' => $details->recordedBy?->id,
            'note' => $details->note,
        ]);
    }
}
