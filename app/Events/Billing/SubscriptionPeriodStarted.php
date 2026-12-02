<?php

namespace App\Events\Billing;

use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A paid period began, at activation or renewal. The credit ledger (SPEC-111)
 * grants the period's included credits, valid until the period ends.
 */
class SubscriptionPeriodStarted
{
    use Dispatchable;

    public function __construct(
        public readonly Subscription $subscription,
        public readonly SubscriptionPeriod $period,
        public readonly bool $activation = false,
    ) {}
}
