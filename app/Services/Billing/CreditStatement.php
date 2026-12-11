<?php

namespace App\Services\Billing;

use App\Enums\CreditEntryKind;
use App\Enums\CreditGrantSource;
use App\Enums\CreditScope;
use App\Enums\MeterFeature;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use App\Models\Hotel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What an account's credit screens show (spec 035, FR-028): the balance and
 * its grants, and credits used per AI action and per hotel. Credits only: no
 * rate, cost or currency (FR-029).
 *
 * $hotelIds limits the per-hotel figures to the hotels the caller reaches
 * (clarification 2026-12-02); null means every hotel. Account figures (the
 * total and the grants) are always whole.
 */
class CreditStatement
{
    public function __construct(private readonly CreditBalances $balances) {}

    /** @return array<string, mixed> */
    public function balance(string $accountId, ?array $hotelIds = null): array
    {
        $cached = CreditBalance::query()->find($accountId);
        $available = $this->balances->available($accountId);
        $period = $this->period($cached);

        $grants = CreditGrant::query()->spendable()
            ->where('hotel_group_id', $accountId)
            ->where('scope', CreditScope::ACCOUNT)
            ->orderBy('expires_at')
            ->get();

        $planGrant = $grants->first(fn (CreditGrant $grant) => $grant->source->isPeriodGrant());

        $onboarding = CreditGrant::query()->spendable()
            ->where('hotel_group_id', $accountId)
            ->where('scope', CreditScope::KNOWLEDGE)
            ->when($hotelIds !== null, fn (Builder $q) => $q->whereIn('hotel_id', $hotelIds))
            ->with('hotel:id,name')
            ->get();

        return [
            'balance' => $available,
            'state' => match (true) {
                $available <= 0 => 'exhausted',
                $period !== null && $period['used_percent'] >= 80 => 'low',
                default => 'available',
            },
            'overdraft' => (int) ($cached?->overdraft ?? 0),
            'period' => $period,
            'plan_credits' => $planGrant ? [
                'source' => $planGrant->source->value,
                'remaining' => $planGrant->remaining,
                'expires_at' => $planGrant->expires_at->toIso8601String(),
            ] : null,
            'other_grants' => $grants->reject(fn (CreditGrant $grant) => $grant === $planGrant)->values()->map(fn (CreditGrant $grant) => [
                'id' => $grant->id,
                'source' => $grant->source->value,
                'credits' => $grant->credits,
                'remaining' => $grant->remaining,
                'expires_at' => $grant->expires_at->toIso8601String(),
            ])->all(),
            'onboarding' => $onboarding->map(fn (CreditGrant $grant) => [
                'hotel_id' => $grant->hotel_id,
                'hotel_name' => $grant->hotel?->name,
                'remaining' => $grant->remaining,
                'expires_at' => $grant->expires_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Credits used per AI action and per hotel between $from and $to.
     *
     * @return array<string, mixed>
     */
    public function usage(string $accountId, CarbonInterface $from, CarbonInterface $to, ?array $hotelIds = null): array
    {
        $debits = fn () => CreditEntry::query()
            ->where('hotel_group_id', $accountId)
            ->where('kind', CreditEntryKind::DEBIT)
            ->whereBetween('occurred_at', [$from, $to])
            ->when($hotelIds !== null, fn (Builder $q) => $q->whereIn('hotel_id', $hotelIds));

        $byAction = $debits()->groupBy('feature_code')
            ->selectRaw('feature_code, -SUM(credits) AS credits')
            ->get()
            ->map(fn ($row) => [
                'feature_code' => $row->feature_code,
                'label' => MeterFeature::tryFrom($row->feature_code)?->label() ?? $row->feature_code,
                'credits' => (int) $row->credits,
            ])->sortByDesc('credits')->values();

        $hotelNames = Hotel::withTrashed()->where('hotel_group_id', $accountId)->pluck('name', 'id');

        $byHotel = $debits()->groupBy('hotel_id')
            ->selectRaw('hotel_id, -SUM(credits) AS credits')
            ->get()
            ->map(fn ($row) => [
                'hotel_id' => $row->hotel_id,
                'hotel_name' => $hotelNames[$row->hotel_id] ?? null,
                'credits' => (int) $row->credits,
            ])->sortByDesc('credits')->values();

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'total' => $byAction->sum('credits'),
            'by_action' => $byAction->all(),
            'by_hotel' => $byHotel->all(),
            'complete' => $hotelIds === null || Hotel::query()->where('hotel_group_id', $accountId)->whereNotIn('id', $hotelIds)->doesntExist(),
        ];
    }

    /** When the current period started: its plan or trial grant, else the account's first credit. */
    public function periodStart(string $accountId): CarbonInterface
    {
        if ($started = CreditBalance::query()->find($accountId)?->period_started_at) {
            return $started;
        }

        $first = CreditEntry::query()->where('hotel_group_id', $accountId)->min('occurred_at');

        return $first !== null ? Carbon::parse($first) : now();
    }

    /** @return array<string, mixed>|null */
    private function period(?CreditBalance $cached): ?array
    {
        if ($cached?->period_key === null) {
            return null;
        }

        $grant = CreditGrant::query()->where('idempotency_key', $cached->period_key)->first();
        // What the period had: what it used plus what is left (as CreditAlerts counts it).
        $used = $this->balances->usedInPeriod($cached);
        $available = $used + $this->balances->available($cached->hotel_group_id);

        return [
            'key' => $cached->period_key,
            'source' => $grant?->source === CreditGrantSource::TRIAL ? 'trial' : 'plan_period',
            'starts_at' => $cached->period_started_at->toIso8601String(),
            'ends_at' => $grant?->expires_at?->toIso8601String(),
            'available' => $available,
            'used' => $used,
            'used_percent' => $available > 0 ? (int) min(100, floor($used * 100 / $available)) : 100,
        ];
    }
}
