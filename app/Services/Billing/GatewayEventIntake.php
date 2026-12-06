<?php

namespace App\Services\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventStatus;
use App\Models\GatewayEvent;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\GatewayEventData;

/**
 * Stores one verified provider event, once per provider and provider event
 * id (spec 036, R2). Shared by the webhook and by asking the provider for an
 * attempt's result (spec 038, FR-009), so a result that arrives by both routes
 * is one event, applied once (FR-014a).
 *
 * Only references that exist are kept; anything else leaves the event
 * unmatched. wasRecentlyCreated on the result says whether it is new.
 */
class GatewayEventIntake
{
    public function record(PaymentGateway $gateway, GatewayEventData $data): GatewayEvent
    {
        $attempt = $data->attemptId && str()->isUuid($data->attemptId) ? PaymentAttempt::query()->find($data->attemptId) : null;
        // A provider may send back only our attempt reference: its order is the attempt's.
        $order = $data->orderId && str()->isUuid($data->orderId) ? Order::query()->find($data->orderId) : null;
        $order ??= $attempt ? Order::query()->find($attempt->order_id) : null;
        $accountId = $order?->hotel_group_id
            ?? ($data->accountId && str()->isUuid($data->accountId) ? HotelGroup::query()->whereKey($data->accountId)->value('id') : null);

        return GatewayEvent::query()->firstOrCreate(
            ['provider' => $gateway->name(), 'provider_event_id' => $data->providerEventId],
            [
                'type' => $data->type,
                'hotel_group_id' => $accountId,
                'order_id' => $order?->id,
                'payment_attempt_id' => $attempt?->id,
                'amount_minor' => $data->amountMinor,
                'currency' => $data->currency,
                'provider_reference' => $data->providerReference,
                'failure_reason' => $data->failureReason,
                'status' => GatewayEventStatus::RECEIVED,
                'payload' => $data->payload,
                'received_at' => now(),
            ],
        );
    }
}
