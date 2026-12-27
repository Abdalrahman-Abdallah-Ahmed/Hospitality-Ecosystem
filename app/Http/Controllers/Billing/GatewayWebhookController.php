<?php

namespace App\Http\Controllers\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventStatus;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Http\Controllers\Controller;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Services\Billing\GatewayEventIntake;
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
    public function __invoke(Request $request, string $provider, PaymentGateway $gateway, GatewayEventIntake $intake): JsonResponse
    {
        abort_if(! $gateway->available() || $gateway->name() !== $provider, 404);

        try {
            $data = $gateway->parseWebhook($request);
        } catch (InvalidGatewaySignature) {
            // The application log, not the audit log, so unsigned traffic cannot flood it.
            Log::warning('Payment webhook refused: signature does not verify.', ['provider' => $provider, 'ip' => $request->ip()]);

            return apiResponse(__('Invalid signature.'), 400);
        }

        $event = $intake->record($gateway, $data);

        // New, or stored but still not applied minutes later (the job is
        // idempotent): processed in the background. A resent event already
        // applied, or still queued, changes nothing.
        if ($event->wasRecentlyCreated || ($event->status === GatewayEventStatus::RECEIVED && $event->received_at->lt(now()->subMinutes(5)))) {
            ProcessGatewayEventJob::dispatch($event->id)->afterCommit();
        }

        return apiResponse('Received.', 200);
    }
}
