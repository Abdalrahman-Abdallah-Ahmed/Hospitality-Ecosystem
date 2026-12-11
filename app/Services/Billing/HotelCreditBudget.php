<?php

namespace App\Services\Billing;

use App\Enums\CreditEntryKind;
use App\Enums\NotificationKind;
use App\Models\CreditEntry;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Notifications\StaffNotices;
use App\Support\Settings\AccountSettings;
use Carbon\CarbonInterface;

/**
 * The owner's monthly credit limit per hotel (spec 039, FR-044 – FR-049,
 * research R6). A limit caps one hotel's use of the shared balance; it never
 * grants credits the account does not have. Usage is the hotel's debits in
 * the account's current billing period, read from the ledger entries, never
 * from the balance (CreditsNeverBlockTest).
 */
class HotelCreditBudget
{
    public function __construct(
        private readonly CreditStatement $statements,
        private readonly StaffNotices $notices,
    ) {}

    /** Null when the owner set no limit for the hotel. */
    public function limit(Hotel $hotel): ?int
    {
        $account = $hotel->hotelGroup;
        $limits = $account ? (array) AccountSettings::for($account)->get('credit_budget.hotel_limits') : [];

        return isset($limits[$hotel->getKey()]) ? (int) $limits[$hotel->getKey()] : null;
    }

    /** The credits the hotel's AI used since the period started. */
    public function used(Hotel $hotel, ?CarbonInterface $since = null): int
    {
        return -(int) CreditEntry::query()
            ->where('hotel_group_id', $hotel->hotel_group_id)
            ->where('hotel_id', $hotel->getKey())
            ->where('kind', CreditEntryKind::DEBIT->value)
            ->where('occurred_at', '>=', $since ?? $this->periodStart($hotel))
            ->sum('credits');
    }

    public function reached(Hotel $hotel): bool
    {
        $limit = $this->limit($hotel);

        return $limit !== null && $this->used($hotel) >= $limit;
    }

    public function periodStart(Hotel $hotel): CarbonInterface
    {
        return $this->statements->periodStart($hotel->hotel_group_id);
    }

    /**
     * After a debit for the hotel: tell its admins and the owner once per
     * period when the limit is near, and once when it is reached (FR-046,
     * FR-047). The account's limits are read first, so a debit of a hotel
     * with no limit costs one query. Never throws into the debit.
     */
    public function afterSpend(string $accountId, string $hotelId): void
    {
        rescue(function () use ($accountId, $hotelId) {
            $account = HotelGroup::find($accountId);
            $limit = $account ? (AccountSettings::for($account)->get('credit_budget.hotel_limits')[$hotelId] ?? null) : null;
            $hotel = $limit !== null ? Hotel::find($hotelId)?->setRelation('hotelGroup', $account) : null;

            if (! $hotel) {
                return;
            }

            $since = $this->periodStart($hotel);

            $this->notices->threshold($hotel, (string) $since->getTimestamp(), $this->used($hotel, $since), (int) $limit,
                NotificationKind::CREDIT_LIMIT_NEAR, NotificationKind::CREDIT_LIMIT_REACHED);
        }, report: true);
    }
}
