<?php

namespace App\Events\Billing;

use App\Models\Order;
use App\Models\Subscription;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A plan was upgraded mid-period. The credit ledger (SPEC-111) adds the
 * difference in included credits, in full, valid until $creditsExpireAt
 * (12 months, clarified 2026-11-28).
 */
class SubscriptionUpgraded
{
    use Dispatchable;

    public function __construct(
        public readonly Subscription $subscription,
        public readonly Order $order,
        public readonly int $credits,
        public readonly CarbonInterface $creditsExpireAt,
    ) {}
}
