<?php

namespace App\Services\Billing;

use App\Enums\GatewayEventStatus;
use App\Enums\GatewayEventType;
use App\Models\GatewayEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Support\Observability\PlatformAlerts;
use Illuminate\Support\Facades\DB;

/**
 * Applies one stored provider event (spec 036, R2). Called by
 * ProcessGatewayEventJob inside a transaction holding the event row. Matches
 * the event by the references the platform gave the provider, never by the
 * provider's own session ids alone, and sets the event's final status. Reads
 * only the fields its driver normalized, never the raw payload.
 */
class GatewayEvents
{
    public function __construct(private readonly PaymentAttempts $attempts) {}

    /**
     * Apply a stored event under its row lock, once: an event that is no
     * longer `received` is skipped. Used by ProcessGatewayEventJob, and inline
     * when the platform asked the provider itself (spec 038).
     */
    public function applyLocked(string $eventId): void
    {
        DB::transaction(function () use ($eventId) {
            $event = GatewayEvent::query()->lockForUpdate()->find($eventId);

            if (! $event || $event->status !== GatewayEventStatus::RECEIVED) {
                return;
            }

            $this->apply($event);
        });
    }

    public function apply(GatewayEvent $event): GatewayEvent
    {
        return match ($event->type) {
            GatewayEventType::PAYMENT_SUCCEEDED,
            GatewayEventType::PAYMENT_FAILED,
            GatewayEventType::CHECKOUT_EXPIRED => $this->payment($event),
            GatewayEventType::REFUNDED,
            GatewayEventType::DISPUTED => $this->refundOrDispute($event),
            default => $this->finish($event, GatewayEventStatus::IGNORED),
        };
    }

    private function payment(GatewayEvent $event): GatewayEvent
    {
        $order = $event->order_id ? Order::query()->find($event->order_id) : null;
        $attempt = $event->payment_attempt_id ? PaymentAttempt::query()->find($event->payment_attempt_id) : null;

        if (! $order || ($attempt && $attempt->order_id !== $order->id)) {
            return $this->unmatched($event);
        }

        $event->forceFill(['hotel_group_id' => $order->hotel_group_id]);

        if ($event->type !== GatewayEventType::PAYMENT_SUCCEEDED) {
            match (true) {
                ! $attempt => null,
                $event->type === GatewayEventType::PAYMENT_FAILED => $this->attempts->fail($attempt, $event->failure_reason),
                default => $this->attempts->abandon($attempt),
            };

            return $this->finish($event, GatewayEventStatus::PROCESSED);
        }

        // The amount must be the order's, exactly (FR-007).
        if ($event->amount_minor !== (int) $order->total_minor || strtoupper((string) $event->currency) !== $order->currency) {
            PlatformAlerts::send("billing:gateway:mismatch:{$event->id}", 60, 'Payment amount does not match its order', [
                "Provider: {$event->provider}, event: {$event->provider_event_id}",
                "Account: {$order->hotel_group_id}, order: {$order->id}",
                "Order total: {$order->total_minor} {$order->currency}; reported: {$event->amount_minor} {$event->currency}",
            ]);

            return $this->finish($event, GatewayEventStatus::MISMATCH);
        }

        $attempt ??= $this->attempts->adoptCheckout($order, $event->provider);

        $this->attempts->succeed($attempt, (string) ($event->provider_reference ?? $event->provider_event_id), now());
        $event->forceFill(['payment_attempt_id' => $attempt->id, 'payment_id' => Payment::query()->where('order_id', $order->id)->value('id')]);

        return $this->finish($event, GatewayEventStatus::PROCESSED);
    }

    /**
     * Recorded and alerted only (spec 036, clarification): the order stays paid
     * and no state changes; a super admin decides.
     */
    private function refundOrDispute(GatewayEvent $event): GatewayEvent
    {
        $payment = $event->order_id ? Payment::query()->where('order_id', $event->order_id)->first() : null;

        if (! $payment) {
            return $this->unmatched($event);
        }

        $event->forceFill(['hotel_group_id' => $payment->hotel_group_id, 'payment_id' => $payment->id]);

        PlatformAlerts::send("billing:gateway:{$event->type->value}:{$event->id}", 60, 'Payment '.$event->type->value.': action needed', [
            "Provider: {$event->provider}, event: {$event->provider_event_id}",
            "Account: {$payment->hotel_group_id}, order: {$payment->order_id}, payment: {$payment->id}",
            'The order stays paid and the account unchanged. Record an adjustment or suspend by hand if needed.',
        ]);

        return $this->finish($event, GatewayEventStatus::PROCESSED);
    }

    private function unmatched(GatewayEvent $event): GatewayEvent
    {
        PlatformAlerts::send("billing:gateway:unmatched:{$event->id}", 60, 'Payment event matches no order', [
            "Provider: {$event->provider}, event: {$event->provider_event_id}, type: {$event->type->value}",
        ]);

        return $this->finish($event, GatewayEventStatus::UNMATCHED);
    }

    private function finish(GatewayEvent $event, GatewayEventStatus $status): GatewayEvent
    {
        $event->forceFill(['status' => $status, 'processed_at' => now()])->save();

        return $event;
    }
}
