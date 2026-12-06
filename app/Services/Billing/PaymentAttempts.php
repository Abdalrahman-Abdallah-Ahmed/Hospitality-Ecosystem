<?php

namespace App\Services\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentAttemptTrigger;
use App\Exceptions\Billing\OnlinePaymentUnavailable;
use App\Exceptions\Billing\OrderNotPayable;
use App\Exceptions\BillingRuleException;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Billing\Gateway\CheckoutSession;
use App\Services\Billing\Gateway\PaymentDetails;
use App\Support\Observability\PlatformAlerts;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Gateway payment attempts (spec 036): the owner pays an order on the
 * provider's checkout page. Nothing is charged without the owner, and no card
 * or provider token is kept by the platform. Records every attempt and its
 * outcome; the driver only talks to the provider. A successful attempt ends in
 * SubscriptionPayments::confirmPaid().
 *
 * Lock order everywhere here: order, then attempt, then subscription.
 */
class PaymentAttempts
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly SubscriptionPayments $payments,
    ) {}

    /**
     * Open a checkout page for the order. A new checkout replaces any page
     * still open for it. If the owner still pays on an older page, that
     * success pays the order anyway, or is flagged for a refund if it was paid
     * meanwhile (succeed()).
     *
     * @return array{attempt: PaymentAttempt, session: CheckoutSession}
     */
    public function startCheckout(Order $order, User $by): array
    {
        $attempt = DB::transaction(function () use ($order, $by) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertPayable($order);

            PaymentAttempt::query()->where('order_id', $order->id)->where('status', PaymentAttemptStatus::PENDING)
                ->update(['status' => PaymentAttemptStatus::ABANDONED, 'completed_at' => now()]);

            return $this->newAttempt($order, $by);
        });

        $session = $this->gateway->checkout($order, $attempt, (string) config('billing.gateway.return_url'));
        $attempt->update(['provider_session_id' => $session->providerSessionId]);

        return ['attempt' => $attempt, 'session' => $session];
    }

    /**
     * The provider took the money: pay the order, once (FR-006). A success
     * always wins over an earlier `failed` or `abandoned` (the money is taken);
     * nothing undoes a success (FR-015).
     *
     * If the order was already paid by another attempt, or voided, the money
     * was taken twice: the attempt is kept as succeeded with
     * `failure_reason: duplicate_payment` and super admins are alerted to
     * refund it. Never thrown back at the provider's webhook.
     */
    public function succeed(PaymentAttempt $attempt, string $providerReference, CarbonInterface $at): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $providerReference, $at) {
            $order = Order::query()->lockForUpdate()->findOrFail($attempt->order_id);
            $attempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            // This attempt already paid the order (the provider sent its success
            // twice, maybe under another reference).
            if ($attempt->status === PaymentAttemptStatus::SUCCEEDED || $order->payment?->payment_attempt_id === $attempt->id) {
                return $attempt;
            }

            try {
                $this->payments->confirmPaid($order, $providerReference, PaymentDetails::gateway($attempt->provider, $attempt, $at));
            } catch (OrderNotPayable) {
                $attempt->update(['status' => PaymentAttemptStatus::SUCCEEDED, 'failure_reason' => 'duplicate_payment', 'completed_at' => now()]);

                PlatformAlerts::send("billing:duplicate-payment:{$attempt->id}", 60, 'A payment needs a refund', [
                    "Provider: {$attempt->provider}, reference: {$providerReference}",
                    "Account: {$order->hotel_group_id}, order: {$order->id}, attempt: {$attempt->id}",
                    'The order was already paid by another payment, or voided. Refund this one at the provider.',
                ]);

                return $attempt;
            }

            if ($attempt->status !== PaymentAttemptStatus::SUCCEEDED) {
                $attempt->update(['status' => PaymentAttemptStatus::SUCCEEDED, 'failure_reason' => null, 'completed_at' => now()]);
            }

            return $attempt;
        });
    }

    public function fail(PaymentAttempt $attempt, ?string $reason): PaymentAttempt
    {
        return $this->close($attempt, PaymentAttemptStatus::FAILED, $reason);
    }

    public function abandon(PaymentAttempt $attempt): PaymentAttempt
    {
        return $this->close($attempt, PaymentAttemptStatus::ABANDONED, null);
    }

    /**
     * An attempt for a provider success that names an order but no attempt of
     * ours (the owner paid on a page we did not open from here).
     */
    public function adoptCheckout(Order $order, string $provider): PaymentAttempt
    {
        return $this->newAttempt($order, null, $provider);
    }

    private function close(PaymentAttempt $attempt, PaymentAttemptStatus $status, ?string $reason): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $status, $reason) {
            $attempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($attempt->status->isFinal()) {
                return $attempt;
            }

            $attempt->update(['status' => $status, 'failure_reason' => $reason, 'completed_at' => now()]);

            return $attempt;
        });
    }

    private function newAttempt(Order $order, ?User $by, ?string $provider = null): PaymentAttempt
    {
        return PaymentAttempt::create([
            'hotel_group_id' => $order->hotel_group_id,
            'order_id' => $order->id,
            'provider' => $provider ?? $this->gateway->name(),
            'trigger' => PaymentAttemptTrigger::CHECKOUT,
            'status' => PaymentAttemptStatus::PENDING,
            'started_by' => $by?->id,
        ]);
    }

    private function assertPayable(Order $order): void
    {
        if (! $this->gateway->available()) {
            throw new OnlinePaymentUnavailable;
        }

        if ($order->paid_at !== null) {
            throw new BillingRuleException(__('billing.already_paid'), 409, 'already_paid');
        }

        if (! $order->kind->isPayable() || $order->isVoided()) {
            throw new BillingRuleException(__('billing.voided'), 409, 'voided');
        }

        if (! $this->gateway->supportsCurrency($order->currency)) {
            throw new BillingRuleException(__('billing.currency_not_supported'), 422, 'currency_not_supported');
        }
    }
}
