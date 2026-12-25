<?php

namespace App\Support\Sales;

use App\Models\Hotel;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The one filtered query behind the sales list and its totals, so the two can
 * never disagree (spec 049, research R9).
 *
 * Always one hotel, the one the request works in: its days decide which sales
 * a date includes.
 */
class SaleQuery
{
    /**
     * @param  array<string, mixed>  $filters  the validated query of SaleIndexRequest
     * @return Builder<Sale>
     */
    public static function for(Hotel $hotel, array $filters): Builder
    {
        [$from, $to] = self::period($hotel, $filters['from'] ?? null, $filters['to'] ?? null);

        return Sale::query()
            ->where('sales.hotel_id', $hotel->id)
            ->where('sold_at', '>=', $from->utc())
            ->where('sold_at', '<', $to->addDay()->utc())
            ->when($filters['category'] ?? null, fn (Builder $query, string $category) => $query->where('category', $category))
            ->when($filters['guest_id'] ?? null, fn (Builder $query, string $guestId) => $query->where('guest_id', $guestId))
            ->when($filters['no_guest'] ?? false, fn (Builder $query) => $query->whereNull('guest_id'))
            ->search($filters['search'] ?? null);
    }

    /**
     * What the hotel received, by currency and category. Voided sales never
     * count, and currencies are never added together.
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, currencies: Collection<int, array<string, mixed>>}
     */
    public static function totals(Hotel $hotel, array $filters): array
    {
        [$from, $to] = self::period($hotel, $filters['from'] ?? null, $filters['to'] ?? null);
        $money = fn (float $amount) => number_format($amount, 2, '.', '');

        $currencies = self::for($hotel, $filters)
            ->active()
            ->toBase()
            ->groupBy('currency', 'category')
            ->selectRaw('currency, category, sum(amount) as total, count(*) as sales')
            ->orderBy('currency')
            ->orderByDesc('total')
            ->get()
            ->groupBy('currency')
            ->map(fn (Collection $rows, string $currency) => [
                'currency' => $currency,
                'total' => $money($rows->sum(fn ($row) => (float) $row->total)),
                'count' => (int) $rows->sum('sales'),
                'categories' => $rows->map(fn ($row) => [
                    'category' => $row->category,
                    'total' => $money((float) $row->total),
                    'count' => (int) $row->sales,
                ])->values(),
            ])
            ->values();

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currencies' => $currencies];
    }

    /**
     * The first and last hotel day, each at its start in the hotel's time.
     * This month by default; a missing end follows the one given.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function period(Hotel $hotel, ?string $from, ?string $to): array
    {
        $timezone = $hotel->timezone ?: 'UTC';
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $first = $from ? CarbonImmutable::parse($from, $timezone)->startOfDay() : null;
        $last = $to ? CarbonImmutable::parse($to, $timezone)->startOfDay() : null;

        return [
            $first ?? ($last ?? $today)->startOfMonth(),
            $last ?? ($first?->greaterThan($today) ? $first : $today)->endOfMonth()->startOfDay(),
        ];
    }
}
