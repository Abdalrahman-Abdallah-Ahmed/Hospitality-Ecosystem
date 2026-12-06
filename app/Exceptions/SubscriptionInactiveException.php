<?php

namespace App\Exceptions;

use App\Enums\SubscriptionState;
use App\Models\HotelGroup;

/**
 * No AI runs for a read-only account (spec 034, FR-015): expired, or
 * billing-suspended for an unpaid order (spec 036), each with its own reason.
 */
class SubscriptionInactiveException extends AiRefusedException
{
    public function __construct(public readonly HotelGroup $account, public readonly ?SubscriptionState $state = null)
    {
        parent::__construct("Account [{$account->id}] has no active subscription; AI is stopped.");
    }

    public function reason(): string
    {
        return $this->state?->readOnlyReason() ?? 'subscription_inactive';
    }

    public function publicMessage(): string
    {
        return __('billing.'.$this->reason());
    }
}
