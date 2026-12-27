<?php

namespace App\Services\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentAttemptTrigger;
use App\Exceptions\Billing\GatewayUnavailable;
use App\Exceptions\Billing\OnlinePaymentUnavailable;
use App\Exceptions\Billing\OrderNotPayable;
use App\Exceptions\BillingRuleException;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Billing\Gateway\PaymentDetails;
use App\Support\Localization\Locale;
use App\Support\Observability\PlatformAlerts;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
    /** A pending attempt with no page yet, younger than this, is still being opened. */
    private const OPENING_SECONDS = 30;

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly SubscriptionPayments $payments,
        private readonly GatewayEventIntake $intake,
    ) {}

    /**
     * A checkout page for the order. While one is still open, the owner gets
     * it back and no second page is opened (spec 038, FR-002a). Otherwise a
     * new attempt is opened; older pending attempts stay pending and are
     * checked with the provider until abandonExpired() ends them. If the owner
     * still pays on an older page, that success pays the order anyway, or is
     * flagged for a refund if it was paid meanwhile (succeed()).
     *
     * The attempt carries the page: `checkout_url` and `expires_at`.
     *
     * @return array{attempt: PaymentAttempt, reused: bool}
     */
    public function startCheckout(Order $order, User $by, string $pageLanguage = Locale::DEFAULT): array
    {
        [$attempt, $reused] = DB::transaction(function () use ($order, $by) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertPayable($order);

            $attempts = PaymentAttempt::query()->where('order_id', $order->id)->where('provider', $this->gateway->name());
            $open = (clone $attempts)->open()->latest('created_at')->first();

            if ($open) {
                return [$open, true];
            }

            // Another request is opening a page for this order right now: one page per order.
            if ((clone $attempts)->where('status', PaymentAttemptStatus::PENDING)->whereNull('checkout_url')
                ->where('created_at', '>', now()->subSeconds(self::OPENING_SECONDS))->exists()) {
                throw new BillingRuleException(__('billing.checkout_starting'), 409, 'checkout_starting');
            }

            return [$this->newAttempt($order, $by), false];
        });

        if ($reused) {
            return ['attempt' => $attempt, 'reused' => true];
        }

        try {
            $session = $this->gateway->checkout($order, $attempt, (string) config('billing.gateway.return_url'), $pageLanguage);
        } catch (GatewayUnavailable $e) {
            $this->fail($attempt, PaymentAttempt::PROVIDER_UNAVAILABLE);

            throw $e;
        }

        $attempt->update(['provider_session_id' => $session->providerSessionId ?: null, 'checkout_url' => $session->url, 'expires_at' => $session->expiresAt]);

        return ['attempt' => $attempt, 'reused' => false];
    }

    /**
     * Ask the provider for a pending attempt's result (spec 038, FR-009). The
     * answer is stored and applied exactly like the same webhook, so whichever
     * arrives second changes nothing. Does nothing for an attempt of another
     * provider or while none is configured; a provider that cannot answer is
     * logged and asked again later.
     */
    public function refresh(PaymentAttempt $attempt): void
    {
        if (! $attempt->isCheckable() || ! $this->gateway->available() || $attempt->provider !== $this->gateway->name()) {
            return;
        }

        try {
            $data = $this->gateway->fetchResult($attempt);
        } catch (GatewayUnavailable) {
            Log::warning('Payment attempt could not be checked with the provider.', ['attempt' => $attempt->id]);

            return;
        }

        if ($data === null) {
            return;
        }

        $event = $this->intake->record($this->gateway, $data);

        if ($event->status !== GatewayEventStatus::RECEIVED) {
            return;
        }

        // Applied now so the owner sees the result; if that fails, the job
        // retries it and alerts when it gives up. GatewayEvents is resolved
        // here because it depends on this class.
        try {
            app(GatewayEvents::class)->applyLocked($event->id);
        } catch (Throwable $e) {
            report($e);
            ProcessGatewayEventJob::dispatch($event->id);
        }
    }

    /**
     * Pending attempts with no result some hours after their page closed are
     * abandoned (spec 038, FR-010); a later verified success still pays. The
     * `pending` condition keeps this from touching an attempt settled meanwhile.
     */
    public function abandonExpired(): int
    {
        $cutoff = PaymentAttempt::checkCutoff();

        return PaymentAttempt::query()->where('status', PaymentAttemptStatus::PENDING)
            ->where(fn ($query) => $query->where('expires_at', '<', $cutoff)
                ->orWhere(fn ($query) => $query->whereNull('expires_at')->where('created_at', '<', $cutoff)))
            ->update(['status' => PaymentAttemptStatus::ABANDONED, 'completed_at' => now(), 'updated_at' => now()]);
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
