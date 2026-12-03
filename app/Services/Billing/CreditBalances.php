<?php

namespace App\Services\Billing;

use App\Enums\AiAgentName;
use App\Enums\CreditEntryKind;
use App\Enums\CreditScope;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an account can still spend (spec 035). Read on every outermost AI run,
 * so it is two indexed reads: the spendable grants (partial index) and the
 * overdraft. Grants past their expiry are left out even before the expiry job
 * has stamped them.
 */
class CreditBalances
{
    /** Account credits left: spendable grants minus the overdraft. May be negative. */
    public function available(string $accountId): int
    {
        $remaining = (int) CreditGrant::query()->spendable()
            ->where('hotel_group_id', $accountId)
            ->where('scope', CreditScope::ACCOUNT)
            ->sum('remaining');

        return $remaining - (int) (CreditBalance::query()->whereKey($accountId)->value('overdraft') ?? 0);
    }

    /** Account credits debited since the period started; onboarding spend is not counted. */
    public function usedInPeriod(CreditBalance $balance): int
    {
        if ($balance->period_started_at === null) {
            return 0;
        }

        return -(int) CreditEntry::query()
            ->where('hotel_group_id', $balance->hotel_group_id)
            ->whereIn('kind', [CreditEntryKind::DEBIT, CreditEntryKind::ADJUSTMENT_DEBIT])
            ->where('occurred_at', '>=', $balance->period_started_at)
            ->where(fn (Builder $q) => $q->whereNull('credit_grant_id')->orWhereIn('credit_grant_id', CreditGrant::query()
                ->where('hotel_group_id', $balance->hotel_group_id)->where('scope', CreditScope::ACCOUNT)->select('id')))
            ->sum('credits');
    }

    /** A hotel's onboarding allowance left (D27). */
    public function onboardingAvailable(?string $hotelId): int
    {
        if ($hotelId === null) {
            return 0;
        }

        return (int) CreditGrant::query()->spendable()
            ->where('hotel_id', $hotelId)
            ->where('scope', CreditScope::KNOWLEDGE)
            ->sum('remaining');
    }

    /**
     * Whether an AI run may start (FR-017): the account has credits, or the run
     * is the hotel's knowledge work and its onboarding allowance has some.
     */
    public function allows(string $accountId, ?string $hotelId, AiAgentName $agent): bool
    {
        if ($this->available($accountId) > 0) {
            return true;
        }

        return $agent->isKnowledgeWork() && $this->onboardingAvailable($hotelId) > 0;
    }
}
