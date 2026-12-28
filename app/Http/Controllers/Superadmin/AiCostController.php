<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Http\Controllers\Controller;
use App\Models\AiUsageLog;
use App\Models\HotelGroup;
use App\Services\AiCost\AiCostReport;
use App\Services\Billing\SubscriptionRevenue;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What each account cost us to serve.
 *
 * WP-8's /api/superadmin/usage answers what a customer used. This answers what we
 * paid to give it to them. The gap between the two is the only number that
 * says whether the business works, and until both existed it could not be
 * computed for any hotel in any month.
 *
 * Three reporting rules are enforced here rather than left to the reader:
 *
 *  1. Every figure carries its basis. A margin without provenance is exactly
 *     the confident-but-unverifiable number this whole framework exists to
 *     prevent, so cost_basis and estimated_rows_pct are always present.
 *  2. Every amount is USD: what providers bill, what is stored, and what
 *     the contract value is recorded in. No figure passes through an
 *     exchange rate.
 *  3. Where no contract value is recorded, margin is null — not zero, and
 *     not a guess.
 */
class AiCostController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $from = isset($validated['from'])
            ? Carbon::parse($validated['from'])->startOfDay()
            : now()->startOfMonth();

        $to = isset($validated['to'])
            ? Carbon::parse($validated['to'])->endOfDay()
            : now()->endOfMonth();

        $rows = AiUsageLog::query()
            ->whereBetween('occurred_at', [$from, $to])
            ->get();

        $byAccount = $rows->groupBy('hotel_group_id');

        $accounts = HotelGroup::query()
            ->orderBy('name')
            ->get()
            ->map(fn (HotelGroup $account) => $this->describe(
                $account,
                $byAccount->get($account->id) ?? collect(),
                $from,
                $to,
            ))
            ->values();

        return apiResponse(__('AI cost fetched successfully.'), 200, [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'currency' => 'USD',
            'accounts' => $accounts,
            'unattributed' => $this->unattributed($byAccount->get(null) ?? collect()),
            'unpriced_models' => $this->unpricedModels($rows),
            'notes' => __('All amounts are USD. Contract value is manually recorded, not invoiced — it is what someone agreed by hand, and no invoice exists behind it.'),
        ]);
    }

    /**
     * @param  Collection<int, AiUsageLog>  $rows
     */
    private function describe(HotelGroup $account, Collection $rows, Carbon $from, Carbon $to): array
    {
        $costUsd = $this->sum($rows);
        $calls = $rows->count();

        return [
            'hotel_group_id' => $account->id,
            'account' => $account->name,
            'ai_cost_usd' => $this->money($costUsd),
            'calls' => $calls,
            'cost_per_call_usd' => $calls === 0 ? null : $this->money($costUsd / $calls),
            'by_trigger' => $this->byTrigger($rows),
            'by_model' => $this->by($rows, 'model'),
            'by_hotel' => $this->by($rows, 'hotel_id'),
            'by_capability' => $this->byCapability($rows),
            // What retries cost. A call that retried three times cost four
            // calls, and this is the part of the bill that bought nothing.
            'retry_cost_usd' => $this->money($this->sum($rows->where('attempt', '>', 1))),
            'failed_calls' => $rows->where('succeeded', false)->count(),
            ...$this->margin($account, $costUsd, $from, $to),
            ...$this->basis($rows),
        ];
    }

    /**
     * Cost split by what set it off — the split that separates spend we
     * control from spend guests drive. Every kind is present even at zero, so
     * the absence of guest-driven cost is visible rather than merely missing.
     *
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<string, float>
     */
    private function byTrigger(Collection $rows): array
    {
        $split = [];

        foreach (AiTriggerKind::cases() as $kind) {
            $split[$kind->value] = $this->money($this->sum($rows->where('trigger_kind', $kind)));
        }

        return $split;
    }

    /**
     * Cost per AI capability — the agent of the run each call belonged to —
     * keyed and labelled exactly as the usage reports are, so what an
     * account used and what it cost us can be read side by side (SPEC-091).
     * Only capabilities that made calls are listed, like the other splits.
     *
     * A group with any estimated row is flagged: its total includes a guess,
     * typically a model with no price on file that day.
     *
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function byCapability(Collection $rows): array
    {
        return $rows->groupBy(fn (AiUsageLog $row) => ($row->capability ?? AiAgentName::UNATTRIBUTED)->value)
            ->map(function (Collection $group, string $capability) {
                $costUsd = $this->sum($group);

                return [
                    'label' => AiAgentName::from($capability)->label(),
                    'calls' => $group->count(),
                    'input_tokens' => (int) $group->sum(fn (AiUsageLog $row) => $row->input_tokens + $row->cached_tokens),
                    'output_tokens' => (int) $group->sum('output_tokens'),
                    'ai_cost_usd' => $this->money($costUsd),
                    'cost_is_estimated' => $group->contains('cost_is_estimated', true),
                ];
            })
            ->sortByDesc('ai_cost_usd')
            ->all();
    }

    /**
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<string, float>
     */
    private function by(Collection $rows, string $column): array
    {
        return $rows->whereNotNull($column)
            ->groupBy($column)
            ->map(fn (Collection $group) => $this->money($this->sum($group)))
            ->sortDesc()
            ->all();
    }

    /**
     * Margin, or an explicit null and the reason there is none (spec 034,
     * FR-029).
     *
     * Revenue is the account's orders, net of VAT, apportioned by time over
     * the range and converted to USD at the rate in effect when each order's
     * service began. With no order, or no rate, margin is null: zero would be
     * a lie and a guess would be worse.
     *
     * @return array<string, mixed>
     */
    private function margin(HotelGroup $account, float $costUsd, Carbon $from, Carbon $to): array
    {
        $revenue = app(SubscriptionRevenue::class)->forRange($account, $from, $to);
        $usd = $revenue['usd'];
        $cost = $this->money($costUsd);

        return [
            // Null when unknown (no order, no rate) or spread over currencies:
            // never a zero that reads as "earned nothing".
            'revenue' => $revenue['amount_minor'] !== null ? [
                'amount_minor' => $revenue['amount_minor'],
                'currency' => $revenue['currency'],
                'net_of_vat' => true,
            ] : null,
            'exchange_rate' => $revenue['rate'] ? [
                'usd_per_unit' => (string) $revenue['rate']->usd_per_unit,
                'effective_from' => $revenue['rate']->effective_from->toDateString(),
            ] : null,
            'revenue_usd' => $usd,
            'gross_margin' => $usd === null ? null : round($usd - $cost, 2),
            'gross_margin_pct' => $usd === null || $usd <= 0.0 ? null : round((($usd - $cost) / $usd) * 100, 1),
            'margin_basis' => $usd === null ? null : __('subscription orders, apportioned by time'),
            'margin_unavailable_reason' => $revenue['reason'],
        ];
    }

    /**
     * How much of this figure was measured and how much was estimated.
     *
     * Measured cost and estimated cost are different facts and must never be
     * summed into an unlabelled total, so the total is labelled.
     *
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<string, mixed>
     */
    private function basis(Collection $rows): array
    {
        return AiCostReport::basis($rows->count(), $rows->where('cost_is_estimated', true)->count());
    }

    /**
     * Cost we incurred but cannot attribute to any account.
     *
     * Reported rather than dropped. Money we spent is money we spent, and a
     * row we cannot place is a gap worth seeing — it usually means a call
     * site that never declared its context.
     *
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<string, mixed>
     */
    private function unattributed(Collection $rows): array
    {
        $costUsd = $this->sum($rows);

        return [
            'calls' => $rows->count(),
            'ai_cost_usd' => $this->money($costUsd),
            'note' => $rows->isEmpty()
                ? __('Every logged call was attributed to an account.')
                : __('These calls reached a provider without an account behind them. Usually a call site that did not open an AiCostContext; the cost is real either way.'),
        ];
    }

    /**
     * Models whose calls were logged but could not be priced.
     *
     * Their cost reads zero, and a zero that means "not priced" must never be
     * read as a zero that means "free" — so it is named here. config/ai.php
     * supports providers whose prices differ more than thirtyfold, and a
     * model appearing in this list is how a switch nobody flagged becomes
     * visible before the invoice arrives.
     *
     * @param  Collection<int, AiUsageLog>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function unpricedModels(Collection $rows): array
    {
        return $rows->where('cost_is_estimated', true)
            ->where('succeeded', true)
            ->groupBy(fn (AiUsageLog $row) => $row->provider.'/'.$row->model)
            ->map(fn (Collection $group, string $key) => [
                'model' => $key,
                'calls' => $group->count(),
                'note' => __('Logged as an estimate (zero when nothing could be priced) because the pricing package could not fully price this model. Add its rates to config/ai-pricing.php.'),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, AiUsageLog>  $rows
     */
    private function sum(Collection $rows): float
    {
        return (float) $rows->sum(fn (AiUsageLog $row) => (float) $row->cost_usd);
    }

    private function money(float $amount): float
    {
        return AiCostReport::money($amount);
    }
}
