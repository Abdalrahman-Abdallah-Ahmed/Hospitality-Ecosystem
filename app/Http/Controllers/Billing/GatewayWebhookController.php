<?php

namespace App\Http\Controllers\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventStatus;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Http\Controllers\Controller;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Models\GatewayEvent;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\PaymentAttempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Provider webhooks (spec 036, R2). Outside the API key and login on purpose:
 * a provider cannot send our key, so its signature is the only proof, and it
 * is checked before anything is read. Stores each event once and leaves the
 * work to ProcessGatewayEventJob, answering at once. Never echoes the body.
 */
class GatewayWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentGateway $gateway): JsonResponse
    {
        abort_if(! $gateway->available() || $gateway->name() !== $provider, 404);

        try {
            $data = $gateway->parseWebhook($request);
        } catch (InvalidGatewaySignature) {
            // The application log, not the audit log, so unsigned traffic cannot flood it.
            Log::warning('Payment webhook refused: signature does not verify.', ['provider' => $provider, 'ip' => $request->ip()]);

            return apiResponse('Invalid signature.', 400);
        }

        // A resent event: acknowledged, nothing looked up or processed again.
        if (GatewayEvent::query()->where('provider', $gateway->name())->where('provider_event_id', $data->providerEventId)->exists()) {
            return apiResponse('Received.', 200);
        }

        // Only references that exist are kept; anything else is unmatched.
        $attempt = $data->attemptId && str()->isUuid($data->attemptId) ? PaymentAttempt::query()->find($data->attemptId) : null;
        // A provider may send back only our attempt reference: its order is the attempt's.
        $order = $data->orderId && str()->isUuid($data->orderId) ? Order::query()->find($data->orderId) : null;
        $order ??= $attempt ? Order::query()->find($attempt->order_id) : null;
        $accountId = $order?->hotel_group_id
            ?? ($data->accountId && str()->isUuid($data->accountId) ? HotelGroup::query()->whereKey($data->accountId)->value('id') : null);

        $event = GatewayEvent::query()->firstOrCreate(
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

        if ($event->wasRecentlyCreated) {
            ProcessGatewayEventJob::dispatch($event->id)->afterCommit();
        }

        return apiResponse('Received.', 200);
    }
}
