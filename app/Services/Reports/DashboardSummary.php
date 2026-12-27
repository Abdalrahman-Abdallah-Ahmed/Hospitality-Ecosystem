<?php

namespace App\Services\Reports;

use App\Enums\RoomStatusesEnum;
use App\Enums\StayStatus;
use App\Enums\TaskStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\Stay;
use App\Models\Task;
use App\Support\Sales\SaleQuery;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The dashboard's figures, for the dashboard endpoint and the Admin AI
 * (SPEC-055 R4). The queries rely on the hotel tenant scope, exactly as the
 * endpoint always has, so callers run inside the hotel's context.
 */
class DashboardSummary
{
    public const MAX_OCCUPANCY_NIGHTS = 31;

    /**
     * `$today` is the date the figures treat as today. The dashboard endpoint
     * leaves it to the server's date, as it always has; the Admin AI passes
     * the hotel's own date, so "today" matches what the admin was told.
     *
     * @return array<string, mixed> the dashboard body, with models in place of resources
     */
    public function for(Hotel $hotel, ?CarbonInterface $date = null, ?string $today = null): array
    {
        $today ??= now()->toDateString();

        $todayArrivals = Reservation::with(['reservationRooms.roomType', 'reservationRooms.room'])
            ->whereDate('arrival_date', $today)
            ->get();

        $todayDepartures = Reservation::with(['reservationRooms.roomType', 'reservationRooms.room'])
            ->whereDate('departure_date', $today)
            ->get();

        // VIPs staff need to look after right now: checked in, or due today.
        $currentVipStays = fn ($query) => $query->where(fn ($query) => $query
            ->where('status', StayStatus::IN_HOUSE)
            ->orWhere(fn ($query) => $query
                ->where('status', StayStatus::EXPECTED)
                ->whereDate('planned_arrival_date', $today)));

        $vipGuests = Guest::where('is_vip', true)
            ->whereHas('stays', $currentVipStays)
            ->with(['stays' => fn ($query) => $currentVipStays($query)->with('room.roomType')])
            ->orderBy('first_name')
            ->get();

        return [
            'pending_tasks' => Task::where('status', TaskStatus::PENDING)->count(),
            'in_progress_tasks' => Task::where('status', TaskStatus::IN_PROGRESS)->count(),
            'today_arrivals' => $todayArrivals,
            'today_departures' => $todayDepartures,
            'vip_guests' => $vipGuests,
            'occupancy' => $this->occupancyOn($hotel, $date, $today),
            'booking_value_today' => $this->perCurrency($hotel, Reservation::whereDate('created_at', $today), 'reservation_value'),
        ];
    }

    /**
     * The money the hotel received today, on its own day, voided sales left
     * out: the same sales as the sales list shows for that day. Kept out of
     * for(), because it needs `sales.view` and the Admin AI never reads sales.
     *
     * @return list<array{currency: string, amount: string}>
     */
    public function receivedToday(Hotel $hotel): array
    {
        $today = CarbonImmutable::now($hotel->timezone ?: 'UTC')->toDateString();

        return $this->perCurrency($hotel, SaleQuery::for($hotel, ['from' => $today, 'to' => $today])->active(), 'amount');
    }

    /**
     * A money column added up per currency, never across them (spec 052): the
     * hotel's own first, and only it, at zero, when there is nothing.
     *
     * @return list<array{currency: string, amount: string}>
     */
    private function perCurrency(Hotel $hotel, Builder $query, string $column): array
    {
        $main = $hotel->mainCurrency();

        return $query->toBase()
            ->selectRaw("currency, sum({$column}) as total")
            ->groupBy('currency')
            ->havingRaw("sum({$column}) <> 0")
            ->orderByRaw('currency <> ?, currency', [$main])
            ->get()
            ->map(fn (object $row) => ['currency' => $row->currency, 'amount' => number_format((float) $row->total, 2, '.', '')])
            ->all() ?: [['currency' => $main, 'amount' => '0.00']];
    }

    /**
     * Occupancy for one date: today from the live room statuses, any other
     * date from the stays (rooms.status has no history).
     *
     * @return array{date: string, occupied_rooms: int, total_rooms: int, percentage: float|int, basis: string, as_of: string, historical_supported: bool}
     */
    public function occupancyOn(Hotel $hotel, ?CarbonInterface $date = null, ?string $today = null): array
    {
        $today ??= now()->toDateString();
        $requestedDate = $date?->toDateString();
        $isToday = $requestedDate === null || $requestedDate === $today;

        $totalRooms = Room::count();

        if ($isToday) {
            // The live, real-time room-status snapshot — unaffected by whether
            // a stay record exists, so it stays correct even for ad-hoc room
            // states (e.g. maintenance) that never went through a reservation.
            $occupiedRooms = Room::where('status', RoomStatusesEnum::OCCUPIED)->count();
            $basis = 'room_status_snapshot';
        } else {
            // rooms.status has no history, but stays do — this is the only way
            // to answer "what was/will be occupancy on some other date" at all.
            $occupiedRooms = Stay::occupiedRoomsOn($hotel, $date);
            $basis = 'stay_events';
        }

        return [
            'date' => $requestedDate ?? $today,
            'occupied_rooms' => $occupiedRooms,
            'total_rooms' => $totalRooms,
            'percentage' => $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 2) : 0,
            'basis' => $basis,
            'as_of' => now()->toIso8601String(),
            'historical_supported' => true,
        ];
    }

    /**
     * Occupancy night by night, each night computed exactly as the dashboard
     * computes that date.
     *
     * @return list<array{date: string, occupied: int, total: int, percentage: float|int}>
     *
     * @throws DomainRuleException when the range is backwards or longer than MAX_OCCUPANCY_NIGHTS
     */
    public function occupancy(Hotel $hotel, string $from, string $to, ?string $today = null): array
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->startOfDay();

        if ($end->lt($start)) {
            throw new DomainRuleException(__('The end date must be on or after the start date.'), 422);
        }

        if ($start->diffInDays($end) + 1 > self::MAX_OCCUPANCY_NIGHTS) {
            throw new DomainRuleException(trans_choice('Occupancy can be reported for at most :count nights at a time.', self::MAX_OCCUPANCY_NIGHTS), 422);
        }

        $nights = [];

        for ($night = $start; $night->lte($end); $night = $night->addDay()) {
            $day = $this->occupancyOn($hotel, $night, $today);

            $nights[] = [
                'date' => $day['date'],
                'occupied' => $day['occupied_rooms'],
                'total' => $day['total_rooms'],
                'percentage' => $day['percentage'],
            ];
        }

        return $nights;
    }
}
