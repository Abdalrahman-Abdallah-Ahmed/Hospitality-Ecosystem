<?php

namespace App\Exceptions;

use App\Models\HotelGroup;

/** No AI runs for a read-only (expired) account (spec 034, FR-015). */
class SubscriptionInactiveException extends AiRefusedException
{
    public function __construct(public readonly HotelGroup $account)
    {
        parent::__construct("Account [{$account->id}] has no active subscription; AI is stopped.");
    }

    public function reason(): string
    {
        return 'subscription_inactive';
    }

    public function publicMessage(): string
    {
        return __('billing.subscription_inactive');
    }
}
