<?php

namespace App\Services\Billing\Gateway;

use App\Enums\PaymentMethodKind;
use App\Models\PaymentAttempt;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * How an order was paid, for the payment record that confirmPaid() writes
 * (spec 036, R3): through the gateway, or recorded by hand by a super admin.
 */
final class PaymentDetails
{
    public function __construct(
        public readonly PaymentMethodKind $method,
        public readonly CarbonInterface $receivedAt,
        public readonly ?string $provider = null,
        public readonly ?PaymentAttempt $attempt = null,
        public readonly ?User $recordedBy = null,
        public readonly ?string $note = null,
    ) {}

    public static function manual(PaymentMethodKind $method, CarbonInterface $receivedAt, ?User $by, ?string $note = null): self
    {
        return new self($method, $receivedAt, recordedBy: $by, note: $note);
    }

    public static function gateway(string $provider, PaymentAttempt $attempt, CarbonInterface $receivedAt): self
    {
        return new self(PaymentMethodKind::GATEWAY, $receivedAt, $provider, $attempt);
    }
}
