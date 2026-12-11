<?php

namespace App\Exceptions;

use App\Models\Hotel;

/**
 * A hotel used its monthly credit limit, set by the account owner (spec 039,
 * FR-047). Its AI stops as when the account has no credits; the account's
 * other hotels keep working. Guest replies catch it to hand the guest to
 * staff with the hotel's holding message.
 */
class HotelCreditLimitReachedException extends AiRefusedException
{
    public function __construct(public readonly Hotel $hotel)
    {
        parent::__construct("Hotel [{$hotel->id}] reached its monthly credit limit.");
    }

    public function reason(): string
    {
        return 'hotel_credit_limit';
    }

    public function publicMessage(): string
    {
        return __('billing.hotel_credit_limit');
    }
}
