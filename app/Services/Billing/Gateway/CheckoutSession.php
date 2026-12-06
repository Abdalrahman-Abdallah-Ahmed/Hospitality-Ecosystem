<?php

namespace App\Services\Billing\Gateway;

use Carbon\CarbonInterface;

/** A provider page the owner is sent to, to pay an order. */
final class CheckoutSession
{
    public function __construct(
        public readonly string $url,
        public readonly string $providerSessionId,
        public readonly ?CarbonInterface $expiresAt = null,
    ) {}
}
