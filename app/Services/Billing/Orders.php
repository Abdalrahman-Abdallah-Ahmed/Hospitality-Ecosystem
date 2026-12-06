<?php

namespace App\Services\Billing;

use App\Enums\OrderKind;
use App\Events\Billing\OrderVoided;
use App\Exceptions\Billing\OrderNotPayable;
use App\Models\CreditGrant;
use App\Models\Hotel;
use App\Models\Order;
use App\Models\PlanVersion;
use App\Models\Room;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\TopupPack;
use App\Models\User;
use App\Support\Billing\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds orders (spec 034): one line per hotel, each with the room count and
 * band read at that moment, its fee, the proration applied and its net; then
 * VAT on the net subtotal at the rate in effect, stored with the order.
 *
 * Every order has an idempotency key, so building the same one twice returns
 * the first.
 */
class Orders
{
    public function __construct(private readonly CreditLedger $ledger) {}

    /** A full period at the subscription's terms. */
    public function forPeriod(Subscription $subscription, SubscriptionPeriod $period): Order
    {
        return $this->build(
            $subscription,
            OrderKind::PERIOD,
            $period->starts_at,
            $period->ends_at,
            $this->linesFor($subscription, $period->terms['bands']),
            "period:{$period->id}",
            periodId: $period->id,
        );
    }

    /**
     * The first period of a plan chosen from trial or expired. Its period
     * starts only when this is paid, so the service dates are provisional:
     * one month from the choice.
     */
    public function forFirstPeriod(Subscription $subscription, array $terms, CarbonInterface $at, ?User $by): Order
    {
        return $this->build(
            $subscription,
            OrderKind::FIRST_PERIOD,
            $at,
            $at->copy()->addMonthsNoOverflow(),
            $this->linesFor($subscription, $terms['bands']),
            'first:'.Str::uuid7(),
            by: $by,
            currency: $terms['currency'],
        );
    }

    /** The fee difference per hotel for the rest of the current period. */
    public function forUpgrade(Subscription $subscription, array $oldTerms, array $newTerms, CarbonInterface $at, ?User $by): Order
    {
        $period = $subscription->currentPeriod;
        [$num, $den] = $this->remaining($period, $at);

        $lines = [];
        foreach ($this->hotelsWithRooms($subscription) as [$hotel, $rooms]) {
            $old = PlanVersion::bandFor($oldTerms['bands'], $rooms);
            $new = PlanVersion::bandFor($newTerms['bands'], $rooms);
            $lines[] = $this->line($hotel, $rooms, $new, $new['fee_minor'] - $old['fee_minor'], $num, $den);
        }

        return $this->build(
            $subscription, OrderKind::UPGRADE, $at, $period->ends_at, $lines,
            'upgrade:'.Str::uuid7(), periodId: $period->id, by: $by,
        );
    }

    /** A hotel joining an active account mid-period, prorated to the period end. */
    public function forHotelAdded(Subscription $subscription, Hotel $hotel, CarbonInterface $at): Order
    {
        $period = $subscription->currentPeriod;
        [$num, $den] = $this->remaining($period, $at);
        $rooms = $this->roomCounts([$hotel->id])[$hotel->id] ?? 0;
        $band = PlanVersion::bandFor($subscription->terms['bands'], $rooms);

        return $this->build(
            $subscription, OrderKind::HOTEL_ADDED, $at, $period->ends_at,
            [$this->line($hotel, $rooms, $band, $band['fee_minor'], $num, $den)],
            "hotel:{$hotel->id}:{$period->id}", periodId: $period->id,
        );
    }

    /**
     * A top-up pack (spec 035): the pack's price, no lines, and a copy of what
     * was sold, so a later pack edit changes neither the order nor its credits.
     */
    public function forTopup(Subscription $subscription, TopupPack $pack, User $by): Order
    {
        // A double click or a client retry returns the order already waiting
        // for payment, rather than a second one.
        $open = Order::query()
            ->where('subscription_id', $subscription->id)
            ->where('kind', OrderKind::TOPUP)
            ->where('topup_pack_id', $pack->id)
            ->whereNull('paid_at')
            ->notVoided()
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest()
            ->first();

        return $open ?? $this->build(
            $subscription, OrderKind::TOPUP, now(), now(), [],
            'topup:'.Str::uuid7(), by: $by, currency: $pack->currency, net: $pack->price_minor,
            attributes: [
                'topup_pack_id' => $pack->id,
                'topup_terms' => ['name' => $pack->name, 'credits' => $pack->credits, 'validity_months' => $pack->validity_months],
            ],
        );
    }

    /** Cancel an order with an adjustment of the opposite amount. */
    public function void(Order $order, string $reason, ?User $by): Order
    {
        if (! $order->kind->isPayable() || $order->isVoided()) {
            throw OrderNotPayable::voided();
        }

        return DB::transaction(function () use ($order, $reason, $by) {
            // A voided top-up takes back what is left of the credits it added
            // (spec 035); what was already spent stays spent.
            if ($order->kind === OrderKind::TOPUP && $grant = CreditGrant::query()->where('idempotency_key', 'topup:'.$order->id)->first()) {
                $this->ledger->expire($grant, reason: 'order_voided');
            }

            $adjustment = $this->voidingAdjustment($order, $reason, $by);

            OrderVoided::dispatch($order);

            return $adjustment;
        });
    }

    private function voidingAdjustment(Order $order, string $reason, ?User $by): Order
    {
        return Order::create([
            'hotel_group_id' => $order->hotel_group_id,
            'subscription_id' => $order->subscription_id,
            'kind' => OrderKind::ADJUSTMENT,
            'service_from' => $order->service_from,
            'service_to' => $order->service_to,
            'currency' => $order->currency,
            'net_minor' => -$order->net_minor,
            'vat_rate' => $order->vat_rate,
            'vat_minor' => -$order->vat_minor,
            'total_minor' => -$order->total_minor,
            'idempotency_key' => "void:{$order->id}",
            'voids_order_id' => $order->id,
            'reason' => $reason,
            'created_by' => $by?->id,
        ]);
    }

    /** A correction entered by a super admin: a positive or negative net amount. */
    public function adjust(Subscription $subscription, int $netMinor, string $reason, User $by): Order
    {
        $rate = (string) config('billing.vat_rate');
        $vat = Money::vat($netMinor, $rate);
        $currency = $subscription->terms['currency'] ?? $subscription->pending_terms['currency'] ?? 'EGP';

        return Order::create([
            'hotel_group_id' => $subscription->hotel_group_id,
            'subscription_id' => $subscription->id,
            'kind' => OrderKind::ADJUSTMENT,
            'service_from' => now(),
            'service_to' => now(),
            'currency' => $currency,
            'net_minor' => $netMinor,
            'vat_rate' => $rate,
            'vat_minor' => $vat,
            'total_minor' => $netMinor + $vat,
            'idempotency_key' => 'adjust:'.Str::uuid7(),
            'reason' => $reason,
            'created_by' => $by->id,
        ]);
    }

    /**
     * Whether the account's full-period platform fee is higher at $new than at
     * $old, from its hotels and room counts now (R8). Reads them once.
     */
    public function costsMore(Subscription $subscription, array $oldBands, array $newBands): bool
    {
        $old = $new = 0;

        foreach ($this->hotelsWithRooms($subscription) as [, $rooms]) {
            $old += PlanVersion::bandFor($oldBands, $rooms)['fee_minor'];
            $new += PlanVersion::bandFor($newBands, $rooms)['fee_minor'];
        }

        return $new > $old;
    }

    /**
     * Full-fee lines for every hotel of the account at the given bands.
     *
     * @return list<array<string, mixed>>
     */
    private function linesFor(Subscription $subscription, array $bands): array
    {
        $lines = [];

        foreach ($this->hotelsWithRooms($subscription) as [$hotel, $rooms]) {
            $band = PlanVersion::bandFor($bands, $rooms);
            $lines[] = $this->line($hotel, $rooms, $band, $band['fee_minor'], 1, 1);
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private function line(Hotel $hotel, int $rooms, array $band, int $feeMinor, int $num, int $den): array
    {
        return [
            'hotel_id' => $hotel->id,
            'hotel_name' => $hotel->name,
            'room_count' => $rooms,
            'band_min_rooms' => $band['min_rooms'],
            'band_max_rooms' => $band['max_rooms'],
            'fee_minor' => $feeMinor,
            'proration_numerator' => $num,
            'proration_denominator' => $den,
            'net_minor' => Money::prorate($feeMinor, $num, $den),
        ];
    }

    /** @return list<array{0: Hotel, 1: int}> */
    private function hotelsWithRooms(Subscription $subscription): array
    {
        $hotels = Hotel::query()->where('hotel_group_id', $subscription->hotel_group_id)->orderBy('name')->get();
        $counts = $this->roomCounts($hotels->modelKeys());

        return $hotels->map(fn (Hotel $hotel) => [$hotel, $counts[$hotel->id] ?? 0])->all();
    }

    /**
     * Rooms per hotel, any status. Rooms are tenant-scoped; billing is an
     * account-wide question, so the request's hotel scope must not narrow it.
     *
     * @param  list<string>  $hotelIds
     * @return array<string, int>
     */
    private function roomCounts(array $hotelIds): array
    {
        return Room::withoutGlobalScope('hotel')
            ->whereIn('hotel_id', $hotelIds)
            ->groupBy('hotel_id')
            ->selectRaw('hotel_id, count(*) as aggregate')
            ->pluck('aggregate', 'hotel_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /** @return array{0: int, 1: int} seconds left in the period, and its length */
    private function remaining(SubscriptionPeriod $period, CarbonInterface $at): array
    {
        $length = max(1, $period->starts_at->diffInSeconds($period->ends_at, true));
        $left = max(0, (int) $at->diffInSeconds($period->ends_at, false));

        return [(int) min($left, $length), (int) $length];
    }

    /**
     * When a platform order of a paying account falls overdue (spec 036, R4):
     * after the payment window. First-period orders only delay activation and
     * top-ups never make an account overdue. Adjustments are left out too:
     * confirmPaid() and void() both refuse the adjustment kind, so an overdue
     * adjustment could never be settled (plan, As built).
     */
    private function dueAt(Subscription $subscription, OrderKind $kind): ?CarbonInterface
    {
        return $kind->fallsDue() && $subscription->state->isPaying()
            ? now()->addDays((int) config('billing.payment_window_days'))
            : null;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function build(
        Subscription $subscription,
        OrderKind $kind,
        CarbonInterface $from,
        CarbonInterface $to,
        array $lines,
        string $idempotencyKey,
        ?string $periodId = null,
        ?User $by = null,
        ?string $currency = null,
        ?int $net = null,
        array $attributes = [],
    ): Order {
        if ($existing = Order::query()->where('idempotency_key', $idempotencyKey)->first()) {
            return $existing;
        }

        return DB::transaction(function () use ($subscription, $kind, $from, $to, $lines, $idempotencyKey, $periodId, $by, $currency, $net, $attributes) {
            $rate = (string) config('billing.vat_rate');
            $net ??= array_sum(array_column($lines, 'net_minor'));
            $vat = Money::vat($net, $rate);

            $order = Order::create([
                'hotel_group_id' => $subscription->hotel_group_id,
                'subscription_id' => $subscription->id,
                'subscription_period_id' => $periodId,
                'kind' => $kind,
                'service_from' => $from,
                'service_to' => $to,
                'currency' => $currency ?? $subscription->terms['currency'],
                'net_minor' => $net,
                'vat_rate' => $rate,
                'vat_minor' => $vat,
                'total_minor' => $net + $vat,
                'idempotency_key' => $idempotencyKey,
                'created_by' => $by?->id,
                'due_at' => $this->dueAt($subscription, $kind),
                ...$attributes,
            ]);

            $order->lines()->createMany($lines);

            return $order;
        });
    }
}
