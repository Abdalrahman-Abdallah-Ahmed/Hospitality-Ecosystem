<?php

namespace App\Jobs\AiCost;

use App\Enums\QueueLane;
use App\Models\AiUsageLog;
use App\Models\HotelGroup;
use App\Services\Billing\SubscriptionRevenue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Flags any account whose month-to-date AI cost has passed a configured share
 * of what it pays us.
 *
 * It ALERTS ONLY. It does not throttle, downgrade, or limit anything, and it
 * must not be extended to: a thin margin is a commercial conversation or a
 * misconfiguration, and neither is a decision a cron job should make about a
 * paying customer's service. The one thing in this phase that may act on its
 * own is AiSpendCeiling, and that exists to stop runaway loops, not to
 * manage margin.
 *
 * Accounts with no order revenue this month (or no exchange rate) are skipped,
 * not defaulted. We do not know what they pay, so there is no ratio to compute — alerting on a
 * guessed denominator would train people to ignore the alert.
 */
class FlagAiCostOverrunsJob implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct()
    {
        // Short and not AI work: it must never wait behind a long LLM job (spec 017 FR-020).
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    /**
     * @return array<int, array<string, mixed>> the accounts flagged
     */
    public function handle(): array
    {
        $threshold = (float) config('ai_cost.alert_margin_threshold');
        $flagged = [];

        $from = now()->startOfMonth();
        $revenue = app(SubscriptionRevenue::class);

        foreach (HotelGroup::query()->whereHas('subscription', fn ($query) => $query->whereNotNull('plan_version_id'))->get() as $account) {
            $value = $revenue->forRange($account, $from, now())['usd'];

            // No order, or no exchange rate: there is no revenue to compare
            // with, so no ratio. Skipped, never defaulted.
            if (! $value) {
                continue;
            }

            $cost = (float) AiUsageLog::query()
                ->where('hotel_group_id', $account->getKey())
                ->where('occurred_at', '>=', $from)
                ->sum('cost_usd');

            $share = $cost / $value;

            if ($share < $threshold) {
                continue;
            }

            $alert = [
                'hotel_group_id' => $account->getKey(),
                'account' => $account->name,
                'month_to_date_cost_usd' => round($cost, 2),
                'month_to_date_revenue_usd' => round($value, 2),
                'share_of_revenue_pct' => round($share * 100, 1),
                'threshold_pct' => round($threshold * 100, 1),
                'basis' => 'subscription orders, apportioned by time',
                'action' => 'Alert only. Nothing has been throttled or limited.',
            ];

            Log::warning('AI cost has passed the configured share of this account\'s revenue.', $alert);

            $flagged[] = $alert;
        }

        return $flagged;
    }
}
