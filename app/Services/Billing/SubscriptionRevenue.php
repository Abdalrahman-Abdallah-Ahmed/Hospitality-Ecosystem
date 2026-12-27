<?php

namespace App\Services\Billing;

use App\Enums\OrderKind;
use App\Models\ExchangeRate;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Support\Billing\Money;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

/**
 * Platform revenue for margin (spec 034, R12): the net (VAT excluded) of each
 * order whose service time overlaps the range, apportioned by the overlapping
 * time, then converted to USD with the rate in effect when its service began.
 *
 * A first-period order counts only once paid: until then it is a choice, and
 * its service dates are provisional. A top-up (spec 035) counts in full, once
 * paid, in the range its payment falls in. Adjustments and voided orders count for
 * nothing. Amounts are kept per currency, never added across currencies.
 *
 * Revenue only. Cost stays in AiCostReport, and the two meet in the super
 * admin controller (CostVisibilityTest keeps cost out of app/Services/Reports).
 */
class SubscriptionRevenue
{
    /**
     * `amount_minor` and `currency` are null when the orders are in more than
     * one currency; `usd` still sums them. Everything but `reason` is null
     * when there is no revenue or no exchange rate.
     *
     * @return array{amount_minor: int|null, currency: string|null, usd: float|null, rate: ExchangeRate|null, reason: string|null}
     */
    public function forRange(HotelGroup $account, CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = Order::query()
            ->where('hotel_group_id', $account->id)
            ->whereNotIn('kind', [OrderKind::ADJUSTMENT, OrderKind::TOPUP])
            ->where(fn ($paid) => $paid->where('kind', '!=', OrderKind::FIRST_PERIOD)->orWhereNotNull('paid_at'))
            ->notVoided()
            ->where('service_from', '<', $to)
            ->where('service_to', '>', $from)
            ->get();

        // A top-up is a one-off purchase with no service period (spec 035): it
        // counts in full, once paid, in the range it was paid in.
        $topups = Order::query()
            ->where('hotel_group_id', $account->id)
            ->where('kind', OrderKind::TOPUP)
            ->notVoided()
            ->where('paid_at', '>=', $from)
            ->where('paid_at', '<', $to)
            ->get();

        if ($orders->isEmpty() && $topups->isEmpty()) {
            return $this->none(__('No order covers this range, so there is no revenue to compare cost with.'));
        }

        $amounts = [];
        $usd = BigRational::zero();
        $rates = [];
        $rate = null;

        foreach ($orders->concat($topups) as $order) {
            if ($order->kind === OrderKind::TOPUP) {
                $share = BigRational::of($order->net_minor);
                $rateDate = $order->paid_at;
            } else {
                $overlap = max(0, $order->service_from->max($from)->diffInSeconds($order->service_to->min($to), false));
                $length = max(1, $order->service_from->diffInSeconds($order->service_to, true));
                $share = BigRational::of($order->net_minor)->multipliedBy((int) $overlap)->dividedBy((int) $length);
                $rateDate = $order->service_from;
            }

            $key = $order->currency.$rateDate->toDateString();
            $rate = $rates[$key] ??= ExchangeRate::forDate($order->currency, $rateDate);

            if (! $rate) {
                return $this->none(__('No exchange rate for :currency.', ['currency' => $order->currency]));
            }

            $amounts[$order->currency] = ($amounts[$order->currency] ?? BigRational::zero())->plus($share);
            $usd = $usd->plus($share
                ->dividedBy(10 ** Money::minorUnits($order->currency))
                ->multipliedBy(BigRational::of((string) $rate->usd_per_unit)));
        }

        $single = count($amounts) === 1;

        return [
            'amount_minor' => $single ? reset($amounts)->toScale(0, RoundingMode::HalfUp)->toInt() : null,
            'currency' => $single ? array_key_first($amounts) : null,
            'usd' => $usd->toScale(2, RoundingMode::HalfUp)->toFloat(),
            'rate' => $single ? $rate : null,
            'reason' => null,
        ];
    }

    /** @return array{amount_minor: null, currency: null, usd: null, rate: null, reason: string} */
    private function none(string $reason): array
    {
        return ['amount_minor' => null, 'currency' => null, 'usd' => null, 'rate' => null, 'reason' => $reason];
    }
}
