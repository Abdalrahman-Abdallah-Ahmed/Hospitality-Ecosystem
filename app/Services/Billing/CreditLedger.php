<?php

namespace App\Services\Billing;

use App\Enums\CreditEntryKind;
use App\Enums\CreditGrantSource;
use App\Enums\CreditScope;
use App\Enums\MeterFeature;
use App\Exceptions\DomainRuleException;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use App\Models\Hotel;
use App\Models\MeterEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The AI credit ledger (spec 035): the only writer of credit_grants,
 * credit_entries and credit_balances.
 *
 * Every write runs in a transaction that first locks the account's balance
 * row, so grants, debits, expiries and adjustments of one account never
 * interleave. Entries are the truth; a grant's `remaining` and the balance row
 * are caches that rebuild() reproduces from the entries alone (FR-003).
 *
 * Spend order (FR-014): a hotel's onboarding allowance for its knowledge work,
 * then the current period's grant, then other grants by soonest expiry. What
 * no grant covers is an overdraft the next account grant repays (FR-014a).
 */
class CreditLedger
{
    public function __construct(
        private readonly CreditRates $rates,
        private readonly CreditAlerts $alerts,
        private readonly CreditBalances $balances,
    ) {}

    /**
     * Run a ledger call so that it cannot break the write it rides on (a meter
     * event, a hotel): an error is reported, inside a savepoint when the caller
     * holds a transaction, so the caller's transaction survives it. The gap
     * shows in reconciliation.
     */
    public function safely(callable $callback): void
    {
        try {
            DB::transactionLevel() > 0
                ? DB::transaction(fn () => $callback($this))
                : $callback($this);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Add credits. Returns the existing grant when $idempotencyKey was used
     * before, so a replayed event never grants twice (FR-004).
     */
    public function grant(
        string $accountId,
        CreditGrantSource $source,
        int $credits,
        CarbonInterface $expiresAt,
        string $idempotencyKey,
        ?Model $origin = null,
        ?Hotel $hotel = null,
        ?User $by = null,
        ?string $reason = null,
        ?CarbonInterface $at = null,
    ): CreditGrant {
        return DB::transaction(function () use ($accountId, $source, $credits, $expiresAt, $idempotencyKey, $origin, $hotel, $by, $reason, $at) {
            $balance = $this->lock($accountId);

            if ($existing = CreditGrant::query()->where('idempotency_key', $idempotencyKey)->first()) {
                return $existing;
            }

            $at ??= now();
            $scope = $source === CreditGrantSource::ONBOARDING ? CreditScope::KNOWLEDGE : CreditScope::ACCOUNT;

            $grant = new CreditGrant([
                'hotel_group_id' => $accountId,
                'hotel_id' => $hotel?->getKey(),
                'source' => $source,
                'scope' => $scope,
                'origin_type' => $origin?->getMorphClass(),
                'origin_id' => $origin?->getKey(),
                'credits' => $credits,
                'starts_at' => $at,
                'expires_at' => $expiresAt,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'created_by' => $by?->getKey(),
            ]);
            $grant->forceFill(['remaining' => $credits])->save();

            $this->entry($accountId, $source === CreditGrantSource::MANUAL ? CreditEntryKind::ADJUSTMENT_GRANT : CreditEntryKind::GRANT, $credits, $at, [
                'credit_grant_id' => $grant->id,
                'hotel_id' => $hotel?->getKey(),
                'actor_id' => $by?->getKey(),
                'reason' => $reason,
            ]);

            if ($scope === CreditScope::ACCOUNT) {
                $this->repayOverdraft($balance, $grant, $at);
                $this->refresh($balance);

                // A new period: the 80 % notice counts what is used from here.
                if ($source->isPeriodGrant()) {
                    $balance->forceFill(['period_key' => $idempotencyKey, 'period_started_at' => $at])->save();
                }

                $this->alerts->afterGrant($balance);
            }

            return $grant;
        });
    }

    /**
     * A new hotel's one-time allowance for knowledge processing (D27, FR-009),
     * kept out of the account's balance and usable for 12 months.
     */
    public function grantOnboarding(Hotel $hotel): ?CreditGrant
    {
        if (! $hotel->hotel_group_id) {
            return null;
        }

        return $this->grant(
            $hotel->hotel_group_id,
            CreditGrantSource::ONBOARDING,
            (int) config('billing.onboarding_credit_allowance'),
            ($hotel->created_at ?? now())->copy()->addMonths((int) config('billing.onboarding_validity_months')),
            'onboarding:'.$hotel->getKey(),
            origin: $hotel,
            hotel: $hotel,
        );
    }

    /** A deleted or moved hotel's unused allowance expires; it never moves to the account. */
    public function expireOnboarding(Hotel $hotel, string $reason): void
    {
        CreditGrant::query()
            ->where('hotel_id', $hotel->getKey())
            ->where('source', CreditGrantSource::ONBOARDING)
            ->whereNull('expired_at')
            ->each(fn (CreditGrant $grant) => $this->expire($grant, reason: $reason));
    }

    /**
     * Debit one meter event at the account's rates (FR-011, FR-013). Called by
     * MeteringService inside the event's own transaction; a replayed event is
     * never recorded there, and the unique meter_event_id refuses a second
     * debit here.
     */
    public function debitFor(MeterEvent $event): void
    {
        /** @var MeterFeature $feature */
        $feature = $event->feature_code;
        $key = $feature->creditRateKey();

        if ($key === null) {
            return;
        }

        $priced = $this->rates->for($event->hotel_group_id);
        $rate = (int) ($priced['rates'][$key] ?? 0);

        if ($rate <= 0) {
            return;
        }

        DB::transaction(function () use ($event, $feature, $rate, $priced) {
            $balance = $this->lock($event->hotel_group_id);

            $this->draw($balance, $rate * (int) $event->quantity, CreditEntryKind::DEBIT, $event->occurred_at, $event->hotel_id, $feature->isKnowledgeWork(), [
                'meter_event_id' => $event->id,
                'feature_code' => $feature->value,
                'quantity' => $event->quantity,
                'rate' => $rate,
                'credit_rate_set_id' => $priced['credit_rate_set_id'],
            ]);

            $this->alerts->afterSpend($balance);

            // The hotel's own limit (spec 039), told once the debit is committed.
            if ($event->hotel_id) {
                DB::afterCommit(fn () => app(HotelCreditBudget::class)->afterSpend($event->hotel_group_id, $event->hotel_id));
            }
        });
    }

    /**
     * Expire what is left of a grant (FR-016). A no-op for a grant already
     * expired or spent.
     */
    public function expire(CreditGrant $grant, ?CarbonInterface $at = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($grant, $at, $reason) {
            $balance = $this->lock($grant->hotel_group_id);
            $grant = CreditGrant::query()->findOrFail($grant->id);

            if ($grant->expired_at !== null || $grant->remaining <= 0) {
                return;
            }

            $at ??= now();

            $this->entry($grant->hotel_group_id, CreditEntryKind::EXPIRY, -$grant->remaining, $at, [
                'credit_grant_id' => $grant->id,
                'hotel_id' => $grant->hotel_id,
                'reason' => $reason,
            ]);
            $grant->forceFill(['remaining' => 0, 'expired_at' => $at])->save();

            if ($grant->scope === CreditScope::ACCOUNT) {
                $this->refresh($balance);
                $this->alerts->afterSpend($balance);
            }
        });
    }

    /**
     * A super admin adds or removes credits (FR-010). Removal never takes the
     * balance below zero.
     */
    public function adjust(string $accountId, int $credits, string $reason, User $by, ?CarbonInterface $expiresAt = null): void
    {
        if ($credits > 0) {
            $this->grant(
                $accountId,
                CreditGrantSource::MANUAL,
                $credits,
                $expiresAt ?? now()->addMonths((int) config('billing.manual_credit_validity_months')),
                'manual:'.Str::uuid(),
                by: $by,
                reason: $reason,
            );

            return;
        }

        DB::transaction(function () use ($accountId, $credits, $reason, $by) {
            $balance = $this->lock($accountId);
            $available = $this->balances->available($accountId);

            if ($available < -$credits) {
                throw new DomainRuleException(__('billing.credits_below_zero'), 422);
            }

            $this->draw($balance, -$credits, CreditEntryKind::ADJUSTMENT_DEBIT, now(), null, false, [
                'actor_id' => $by->getKey(),
                'reason' => $reason,
            ]);

            $this->alerts->afterSpend($balance);
        });
    }

    /**
     * Recompute an account's grant remainders, overdraft and balance from its
     * entries alone (FR-003).
     *
     * @return array{balance: int, overdraft: int, grants: array<string, int>}
     */
    public function rebuild(string $accountId): array
    {
        $grants = CreditGrant::query()->where('hotel_group_id', $accountId)->get(['id', 'credits', 'scope', 'expired_at']);

        $drawn = CreditEntry::query()
            ->where('hotel_group_id', $accountId)
            ->whereNotNull('credit_grant_id')
            ->whereNotIn('kind', [CreditEntryKind::GRANT->value, CreditEntryKind::ADJUSTMENT_GRANT->value])
            ->groupBy('credit_grant_id')
            ->selectRaw('credit_grant_id, -SUM(credits) AS drawn')
            ->pluck('drawn', 'credit_grant_id');

        $overdrawn = -(int) CreditEntry::query()->where('hotel_group_id', $accountId)->whereNull('credit_grant_id')->sum('credits');
        $repaid = -(int) CreditEntry::query()->where('hotel_group_id', $accountId)->where('kind', CreditEntryKind::REPAYMENT)->sum('credits');
        $overdraft = $overdrawn - $repaid;

        $remaining = [];
        $balance = -$overdraft;

        foreach ($grants as $grant) {
            $remaining[$grant->id] = $grant->credits - (int) ($drawn[$grant->id] ?? 0);

            if ($grant->scope === CreditScope::ACCOUNT && $grant->expired_at === null) {
                $balance += $remaining[$grant->id];
            }
        }

        return ['balance' => $balance, 'overdraft' => $overdraft, 'grants' => $remaining];
    }

    /** Whether the cached balance and remainders equal a rebuild from the entries. */
    public function rebuildMatches(string $accountId): bool
    {
        $rebuilt = $this->rebuild($accountId);
        $cached = CreditBalance::query()->find($accountId);
        $grants = CreditGrant::query()->where('hotel_group_id', $accountId)->pluck('remaining', 'id')->map(fn ($v) => (int) $v)->all();

        return (int) ($cached?->balance ?? 0) === $rebuilt['balance']
            && (int) ($cached?->overdraft ?? 0) === $rebuilt['overdraft']
            && $grants == $rebuilt['grants'];
    }

    /** Lock (creating it the first time) the row every write of the account serialises on. */
    private function lock(string $accountId): CreditBalance
    {
        if ($balance = CreditBalance::query()->lockForUpdate()->find($accountId)) {
            return $balance;
        }

        DB::table('credit_balances')->insertOrIgnore(['hotel_group_id' => $accountId, 'updated_at' => now()]);

        return CreditBalance::query()->lockForUpdate()->findOrFail($accountId);
    }

    /**
     * Take $amount from the account's grants in spend order; the rest is an
     * overdraft. One entry per grant drawn (they share the meter event).
     */
    private function draw(CreditBalance $balance, int $amount, CreditEntryKind $kind, CarbonInterface $at, ?string $hotelId, bool $knowledge, array $attributes): void
    {
        $left = $amount;

        foreach ($this->spendOrder($balance->hotel_group_id, $hotelId, $knowledge, $at) as $grant) {
            $take = min($left, $grant->remaining);

            $this->entry($balance->hotel_group_id, $kind, -$take, $at, [
                ...$attributes,
                'credit_grant_id' => $grant->id,
                'hotel_id' => $hotelId,
            ]);
            $grant->forceFill(['remaining' => $grant->remaining - $take])->save();

            if (($left -= $take) === 0) {
                break;
            }
        }

        if ($left > 0) {
            $this->entry($balance->hotel_group_id, $kind, -$left, $at, [...$attributes, 'hotel_id' => $hotelId]);
            $balance->overdraft += $left;
        }

        $this->refresh($balance);
    }

    /** @return Collection<int, CreditGrant> */
    private function spendOrder(string $accountId, ?string $hotelId, bool $knowledge, CarbonInterface $at): Collection
    {
        $onboarding = $knowledge && $hotelId
            ? CreditGrant::query()->spendable($at)->where('scope', CreditScope::KNOWLEDGE)->where('hotel_id', $hotelId)->orderBy('expires_at')->get()
            : new Collection;

        $account = CreditGrant::query()->spendable($at)
            ->where('hotel_group_id', $accountId)
            ->where('scope', CreditScope::ACCOUNT)
            ->orderByRaw("CASE WHEN source IN ('trial', 'plan_period') THEN 0 ELSE 1 END")
            ->orderBy('expires_at')
            ->orderBy('created_at')
            ->get();

        return $onboarding->concat($account);
    }

    /** A new account grant pays back the overdraft first (FR-014a). */
    private function repayOverdraft(CreditBalance $balance, CreditGrant $grant, CarbonInterface $at): void
    {
        $repay = min($balance->overdraft, $grant->remaining);

        if ($repay <= 0) {
            return;
        }

        $this->entry($balance->hotel_group_id, CreditEntryKind::REPAYMENT, -$repay, $at, ['credit_grant_id' => $grant->id]);
        $grant->forceFill(['remaining' => $grant->remaining - $repay])->save();
        $balance->overdraft -= $repay;
    }

    /** Recompute the cached balance from the grant caches and the overdraft. */
    private function refresh(CreditBalance $balance): void
    {
        $remaining = (int) CreditGrant::query()
            ->where('hotel_group_id', $balance->hotel_group_id)
            ->where('scope', CreditScope::ACCOUNT)
            ->whereNull('expired_at')
            ->where('remaining', '>', 0)
            ->sum('remaining');

        $balance->forceFill(['balance' => $remaining - $balance->overdraft])->save();
    }

    private function entry(string $accountId, CreditEntryKind $kind, int $credits, CarbonInterface $at, array $attributes): CreditEntry
    {
        return CreditEntry::create([
            ...$attributes,
            'hotel_group_id' => $accountId,
            'kind' => $kind,
            'credits' => $credits,
            'occurred_at' => $at,
        ]);
    }
}
