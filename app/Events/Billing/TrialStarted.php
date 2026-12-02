<?php

namespace App\Events\Billing;

use App\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trial began. The credit ledger (SPEC-111) grants the trial allowance,
 * valid until the trial ends.
 */
class TrialStarted
{
    use Dispatchable;

    public function __construct(public readonly Subscription $subscription) {}

    public function credits(): int
    {
        return $this->subscription->trial_credit_allowance;
    }
}
