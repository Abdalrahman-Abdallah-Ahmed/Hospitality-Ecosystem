<?php

namespace App\Exceptions;

use App\Models\HotelGroup;

/**
 * Optional AI stops when an account has no AI credits left (spec 035, FR-017).
 * Guest replies catch it to answer with a fixed message and escalate instead.
 */
class CreditsExhaustedException extends AiRefusedException
{
    public function __construct(public readonly HotelGroup $account)
    {
        parent::__construct("Account [{$account->id}] has no AI credits left.");
    }

    public function reason(): string
    {
        return 'credits_exhausted';
    }

    public function publicMessage(): string
    {
        return __('billing.credits_exhausted');
    }
}
