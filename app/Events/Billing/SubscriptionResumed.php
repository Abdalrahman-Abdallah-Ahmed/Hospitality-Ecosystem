<?php

namespace App\Events\Billing;

use App\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A cancelled subscription was resumed, inside the resume's transaction and
 * row lock. Spec 036 starts grace for an order that fell overdue meanwhile.
 */
class SubscriptionResumed
{
    use Dispatchable;

    public function __construct(public readonly Subscription $subscription) {}
}
