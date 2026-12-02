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
 * its service dates are provisional. Adjustments and voided orders count for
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
            ->where('kind', '!=', OrderKind::ADJUSTMENT)
            ->where(fn ($paid) => $paid->where('kind', '!=', OrderKind::FIRST_PERIOD)->orWhereNotNull('paid_at'))
            ->notVoided()
            ->where('service_from', '<', $to)
            ->where('service_to', '>', $from)
            ->get();

        if ($orders->isEmpty()) {
            return $this->none('No order covers this range, so there is no revenue to compare cost with.');
        }

        $amounts = [];
        $usd = BigRational::zero();
        $rates = [];
        $rate = null;

        foreach ($orders as $order) {
            $overlap = max(0, $order->service_from->max($from)->diffInSeconds($order->service_to->min($to), false));
            $length = max(1, $order->service_from->diffInSeconds($order->service_to, true));
            $share = BigRational::of($order->net_minor)->multipliedBy((int) $overlap)->dividedBy((int) $length);

            $key = $order->currency.$order->service_from->toDateString();
            $rate = $rates[$key] ??= ExchangeRate::forDate($order->currency, $order->service_from);

            if (! $rate) {
                return $this->none("No exchange rate for {$order->currency}.");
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
