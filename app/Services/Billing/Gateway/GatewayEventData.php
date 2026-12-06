<?php

namespace App\Services\Billing\Gateway;

use App\Enums\GatewayEventType;

/**
 * A provider event after its driver verified and normalized it. The order and
 * attempt ids are the references the platform gave the provider.
 */
final class GatewayEventData
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $providerEventId,
        public readonly GatewayEventType $type,
        public readonly ?string $orderId = null,
        public readonly ?string $attemptId = null,
        public readonly ?string $accountId = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?string $providerReference = null,
        public readonly ?string $failureReason = null,
        public readonly array $payload = [],
    ) {}
}
