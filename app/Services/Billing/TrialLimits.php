<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Models\Hotel;
use App\Models\HotelGroup;

/**
 * A trial account holds at most its trial hotel limit (FR-015a, R10). Every
 * path that adds a hotel to an existing account calls this first.
 */
class TrialLimits
{
    /**
     * Call inside the transaction that adds the hotel: the account row is
     * locked first, so two additions at once cannot both pass on the same count.
     */
    public function assertCanAddHotel(HotelGroup $account): void
    {
        HotelGroup::query()->whereKey($account->id)->lockForUpdate()->first();

        $subscription = $account->subscription()->first();

        if ($subscription?->state !== SubscriptionState::TRIAL) {
            return;
        }

        if (Hotel::query()->where('hotel_group_id', $account->id)->count() >= $subscription->trial_hotel_limit) {
            throw new BillingRuleException(__('billing.trial_hotel_limit'), 422, 'trial_hotel_limit');
        }
    }
}
