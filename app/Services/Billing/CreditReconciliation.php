<?php

namespace App\Services\Billing;

use App\Enums\CreditEntryKind;
use App\Enums\MeterFeature;
use App\Models\CreditEntry;
use App\Models\MeterEvent;
use App\Services\Metering\AiUsageSummary;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Checks an account's ledger against what was metered (spec 035, FR-031),
 * computed on request. Debits come only from meter events, and metering never
 * blocks the work it counts (MeteringService::safely), so an event can exist
 * without its debit; this is where that shows.
 *
 * Mismatches:
 *  - meter_without_debit: a priced event with no debit;
 *  - amount_mismatch: a debit that is not its rate × the metered quantity;
 *  - unpriced: an event of an action the account has no rate for.
 * AI usage logs are shown as counts per agent beside the meters: they record
 * provider calls, not actions, so they are not matched one to one.
 */
class CreditReconciliation
{
    private const MAX_MISMATCHES = 500;

    public function __construct(
        private readonly CreditRates $rates,
        private readonly CreditLedger $ledger,
        private readonly AiUsageSummary $usage,
    ) {}

    /** @return array<string, mixed> */
    public function for(string $accountId, CarbonInterface $from, CarbonInterface $to): array
    {
        $rates = $this->rates->for($accountId)['rates'];
        $features = array_values(array_filter(MeterFeature::cases(), fn (MeterFeature $f) => $f->creditRateKey() !== null));

        $events = MeterEvent::query()
            ->where('hotel_group_id', $accountId)
            ->whereIn('feature_code', array_map(fn (MeterFeature $f) => $f->value, $features))
            ->whereBetween('occurred_at', [$from, $to])
            ->get(['id', 'feature_code', 'quantity', 'occurred_at']);

        $debits = CreditEntry::query()
            ->where('hotel_group_id', $accountId)
            ->where('kind', CreditEntryKind::DEBIT)
            ->whereIn('meter_event_id', $events->pluck('id'))
            ->get(['meter_event_id', 'credits', 'rate', 'quantity'])
            ->groupBy('meter_event_id');

        $byFeature = [];
        $mismatches = [];

        foreach ($events as $event) {
            $feature = $event->feature_code;
            $row = &$byFeature[$feature->value];
            $row ??= ['feature_code' => $feature->value, 'metered_quantity' => 0, 'expected_credits' => 0, 'debited_credits' => 0, 'mismatches' => 0];
            $row['metered_quantity'] += $event->quantity;

            $parts = $debits->get($event->id);
            $debited = $parts ? -$parts->sum('credits') : 0;
            $rate = $parts ? (int) $parts->first()->rate : (int) ($rates[$feature->creditRateKey()] ?? 0);
            $expected = $rate * $event->quantity;

            $row['expected_credits'] += $expected;
            $row['debited_credits'] += $debited;

            $mismatch = match (true) {
                $parts === null && ! array_key_exists($feature->creditRateKey(), $rates) => ['type' => 'unpriced'],
                $parts === null && $expected > 0 => ['type' => 'meter_without_debit'],
                $parts !== null && $debited !== $expected => ['type' => 'amount_mismatch', 'expected' => $expected, 'debited' => $debited],
                default => null,
            };

            if ($mismatch !== null) {
                $row['mismatches']++;
                $mismatches[] = [...$mismatch, 'meter_event_id' => $event->id, 'feature_code' => $feature->value, 'occurred_at' => $event->occurred_at->toIso8601String()];
            }

            unset($row);
        }

        $rebuilt = $this->ledger->rebuild($accountId);

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'by_feature' => array_values($byFeature),
            // Provider calls per capability, counts only (no cost).
            'ai_usage_logs' => $this->usage->totals(Carbon::instance($from), Carbon::instance($to), $accountId)
                ->get($accountId, collect())
                ->groupBy('capability')
                ->map(fn ($rows) => (int) $rows->sum('requests'))
                ->all(),
            'mismatches' => array_slice($mismatches, 0, self::MAX_MISMATCHES),
            'truncated' => count($mismatches) > self::MAX_MISMATCHES,
            'balance' => [
                'rebuilt' => $rebuilt['balance'],
                'matches' => $this->ledger->rebuildMatches($accountId),
            ],
        ];
    }
}
