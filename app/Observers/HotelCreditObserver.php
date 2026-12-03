<?php

namespace App\Observers;

use App\Models\Hotel;
use App\Services\Billing\CreditLedger;

/**
 * A hotel's one-time onboarding allowance (spec 035, D27): granted when the
 * hotel is created, expired when it is deleted or moves to another account
 * (it never moves to the account's balance). A ledger error never blocks the
 * hotel write.
 */
class HotelCreditObserver
{
    public function __construct(private readonly CreditLedger $ledger) {}

    public function created(Hotel $hotel): void
    {
        $this->ledger->safely(fn (CreditLedger $ledger) => $ledger->grantOnboarding($hotel));
    }

    public function deleted(Hotel $hotel): void
    {
        $this->ledger->safely(fn (CreditLedger $ledger) => $ledger->expireOnboarding($hotel, 'hotel_deleted'));
    }

    public function updated(Hotel $hotel): void
    {
        if ($hotel->wasChanged('hotel_group_id')) {
            $this->ledger->safely(fn (CreditLedger $ledger) => $ledger->expireOnboarding($hotel, 'hotel_moved'));
        }
    }
}
