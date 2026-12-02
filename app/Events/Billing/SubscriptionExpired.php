<?php

namespace App\Events\Billing;

use App\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;

/** A trial or cancelled subscription ran out; the account is read-only. */
class SubscriptionExpired
{
    use Dispatchable;

    public function __construct(public readonly Subscription $subscription) {}
}
