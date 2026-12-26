<?php

namespace App\Services;

use App\Enums\BookingEndCause;
use App\Enums\ReservationStatus;
use App\Enums\StayStatus;
use App\Exceptions\CheckInOutException;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\Stay;
use App\Models\Task;
use App\Support\Bookings\AffectedBookings;
use App\Support\Localization\Words;
use App\Support\Reservations\ReservationCreator;
use App\Support\Reservations\ReservationLifecycle;
use App\Support\Reservations\ReservationLock;
use App\Support\Reservations\RoomAssignmentRules;
use App\Support\Reservations\RoomHoldConflict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks guests in and out, one room (stay) or a whole reservation at a time
 * (SPEC-024, SPEC-025). The only place a stay becomes in-house or departed
 * outside the reservation import, used by the front-desk endpoints, the
 * Admin AI tools and the deprecated status change on the reservation edit.
 *
 * Every action is one transaction that locks in a fixed order — the
 * reservation, then its lines and stays, then the rooms involved — and checks
 * the rules only after locking, so a repeat or a second desk doing the same
 * thing waits, then finds it done and changes nothing.
 */
class StayLifecycleService
{
    public function __construct(
        private readonly StayService $stays,
        private readonly HousekeepingService $housekeeping,
        private readonly ReservationBookings $bookings,
    ) {}

    /**
     * Checks one room in. `$roomId` names a room for a line that has none
     * (FR-007a); `$at` is an earlier actual time today (FR-010a).
     *
     * @return array{reservation: Reservation, stays: Collection<int, Stay>, warnings: list<array{stay_id: string, message: string}>}
     */
    public function checkIn(Stay $stay, ?string $roomId = null, ?string $at = null): array
    {
        return $this->checkInStays($stay->reservationOrFail(), [$stay->id], $roomId ? [$stay->id => $roomId] : [], $at);
    }

    /**
     * Checks in every expected room of the reservation, or none (FR-009).
     * Rooms already in the house are left as they are.
     *
     * @param  array<string, string>  $roomsByStayId  a room to assign per unassigned stay
     * @return array{reservation: Reservation, stays: Collection<int, Stay>, warnings: list<array{stay_id: string, message: string}>}
     */
    public function checkInReservation(Reservation $reservation, array $roomsByStayId = [], ?string $at = null): array
    {
        return $this->checkInStays($reservation, null, $roomsByStayId, $at);
    }

    /**
     * Checks one room out.
     *
     * @return array{reservation: Reservation, stays: Collection<int, Stay>, cleaning_tasks: Collection<int, Task>, activity_bookings: AffectedBookings}
     */
    public function checkOut(Stay $stay, ?string $at = null): array
    {
        return $this->checkOutStays($stay->reservationOrFail(), [$stay->id], $at);
    }

    /**
     * Checks out several rooms of the reservation as one action: all or none.
     *
     * @param  list<string>  $stayIds
     * @return array{reservation: Reservation, stays: Collection<int, Stay>, cleaning_tasks: Collection<int, Task>, activity_bookings: AffectedBookings}
     */
    public function checkOutRooms(Reservation $reservation, array $stayIds, ?string $at = null): array
    {
        return $this->checkOutStays($reservation, $stayIds, $at);
    }

    /**
     * Checks out every in-house room of the reservation.
     *
     * @return array{reservation: Reservation, stays: Collection<int, Stay>, cleaning_tasks: Collection<int, Task>, activity_bookings: AffectedBookings}
     */
    public function checkOutReservation(Reservation $reservation, ?string $at = null): array
    {
        return $this->checkOutStays($reservation, null, $at);
    }

    /**
     * @param  list<string>|null  $stayIds  null: every expected stay of the reservation
     * @param  array<string, string>  $roomsByStayId
     */
    private function checkInStays(Reservation $reservation, ?array $stayIds, array $roomsByStayId, ?string $at): array
    {
        $hotel = Hotel::findOrFail($reservation->hotel_id);

        return RoomHoldConflict::rethrow(fn () => DB::transaction(function () use ($reservation, $stayIds, $roomsByStayId, $at, $hotel) {
            [$reservation, $stays] = ReservationLock::lock($reservation);
            $reasons = [];

            foreach (array_keys($roomsByStayId) as $stayId) {
                $stay = $stays->get($stayId);

                if (! $stay || $stay->status !== StayStatus::EXPECTED) {
                    $reasons['rooms'][] = __('A room can only be named for a room of this reservation that is waiting to check in.');
                }
            }

            $targets = $stayIds === null
                ? $stays->filter(fn (Stay $stay) => $stay->status === StayStatus::EXPECTED && $stay->isLive())
                : $stays->only($stayIds);

            // Already in the house: nothing to do, and nothing to report (FR-010).
            $toCheckIn = $targets->reject(fn (Stay $stay) => $stay->status === StayStatus::IN_HOUSE);

            if ($toCheckIn->isEmpty() && $stayIds === null && ! $stays->contains(fn (Stay $stay) => $stay->status === StayStatus::IN_HOUSE)) {
                throw CheckInOutException::for(['stays' => [__('Reservation is :status; no room is waiting to check in.', ['status' => Words::status($reservation->status)])]]);
            }

            if ($toCheckIn->isEmpty() && $reasons === []) {
                return $this->checkInResult($reservation, $stayIds === null ? $this->liveStays($reservation) : $targets->values(), []);
            }

            $time = $this->resolveTime($at, $hotel, null, 'checked_in_at', $reasons);
            $rooms = $this->lockRooms($toCheckIn->map(fn (Stay $stay) => $roomsByStayId[$stay->id] ?? $stay->reservationRoom?->room_id ?? $stay->room_id)->filter()->all());

            foreach ($toCheckIn as $stay) {
                foreach ($this->checkInReasons($reservation, $stay, $roomsByStayId[$stay->id] ?? null, $rooms, $hotel) as $key => $message) {
                    $reasons["stays.{$stay->id}.{$key}"][] = $message;
                }
            }

            if ($reasons !== []) {
                $failing = collect(array_keys($reasons))->filter(fn ($key) => str_starts_with($key, 'stays.'))
                    ->map(fn ($key) => explode('.', $key)[1])->unique()->count();

                throw CheckInOutException::for($reasons, $failing > 1 ? trans_choice(':count rooms cannot be checked in.', $failing) : $this->firstMessage($reasons));
            }

            $warnings = [];

            foreach ($toCheckIn as $stay) {
                $room = $rooms->get($roomsByStayId[$stay->id] ?? $stay->reservationRoom?->room_id ?? $stay->room_id);

                if (isset($roomsByStayId[$stay->id])) {
                    $stay->reservationRoom->update(['room_id' => $room->id]);
                }

                if ($stay->room_id !== $room->id) {
                    $stay->update(['room_id' => $room->id]);
                }

                $this->withEnteredAt($stay, $at, fn () => $this->stays->checkIn($stay, $time));
                ReservationCreator::syncRoomOccupancy([$room->id]);

                if (! $this->housekeeping->isReady($room, $hotel)) {
                    $warnings[] = ['stay_id' => $stay->id, 'message' => __('Room :room is not ready (:status).', ['room' => $room->room_number, 'status' => Words::status($room->housekeeping_status)])];
                }
            }

            if ($reservation->status !== ReservationStatus::CHECKED_IN) {
                $reservation->update(['status' => ReservationStatus::CHECKED_IN]);
            }

            return $this->checkInResult($reservation, $stayIds === null ? $this->liveStays($reservation) : $targets->values(), $warnings);
        }));
    }

    /**
     * Why this stay cannot be checked in, keyed by what is wrong (R7). The
     * room is the one named for it, else the one on its line.
     *
     * @param  Collection<string, Room>  $rooms
     * @return array<string, string>
     */
    private function checkInReasons(Reservation $reservation, Stay $stay, ?string $namedRoomId, Collection $rooms, Hotel $hotel): array
    {
        $reasons = [];
        $line = $stay->reservationRoom;

        if (! in_array($reservation->status, [ReservationStatus::CONFIRMED, ReservationStatus::CHECKED_IN], true)) {
            $reasons['reservation_status'] = __('Reservation is :status; only confirmed reservations can be checked in.', ['status' => Words::status($reservation->status)]);
        }

        if (! $stay->isLive() || $stay->status !== StayStatus::EXPECTED) {
            $reasons['stay_status'] = __('This room is :status.', ['status' => Words::status($stay->isLive() ? $stay->status : StayStatus::CANCELLED)]);

            return $reasons;
        }

        $today = $this->today($hotel);

        if ($today < $reservation->arrival_date->toDateString()) {
            $reasons['dates'] = __('Arrival is :date.', ['date' => $reservation->arrival_date->toDateString()]);
        } elseif ($today >= $reservation->departure_date->toDateString()) {
            $reasons['dates'] = __('The departure date has passed; correct the reservation dates first.');
        }

        $assignedRoomId = $line?->room_id;

        if ($namedRoomId !== null) {
            if (! $line) {
                $reasons['room_id'] = __('A room can only be named for a reservation line.');

                return $reasons;
            }

            if ($assignedRoomId !== null && $assignedRoomId !== $namedRoomId) {
                $reasons['room_id'] = __('This line already has room :room; reassign it first.', ['room' => $line->room?->room_number]);

                return $reasons;
            }

            if ($assignedRoomId === null && ($reason = RoomAssignmentRules::reason($line, $rooms->get($namedRoomId)))) {
                $reasons['room_id'] = $reason;

                return $reasons;
            }
        }

        $room = $rooms->get($namedRoomId ?? $assignedRoomId ?? $stay->room_id);

        if (! $room) {
            $reasons['room'] = __('Assign or name a room first.');

            return $reasons;
        }

        if ($room->isOutOfOrder()) {
            $reasons['room'] = __('Room :room is out of order.', ['room' => $room->room_number]);
        } elseif ($this->someoneElseIn($room, $stay)) {
            $reasons['room'] = __('Room :room is occupied.', ['room' => $room->room_number]);
        }

        return $reasons;
    }

    /**
     * @param  list<string>|null  $stayIds  null: every in-house stay of the reservation
     */
    private function checkOutStays(Reservation $reservation, ?array $stayIds, ?string $at): array
    {
        $hotel = Hotel::findOrFail($reservation->hotel_id);

        return DB::transaction(function () use ($reservation, $stayIds, $at, $hotel) {
            [$reservation, $stays] = ReservationLock::lock($reservation);
            $reasons = [];

            $targets = $stayIds === null
                ? $stays->filter(fn (Stay $stay) => $stay->status === StayStatus::IN_HOUSE)
                : $stays->only($stayIds);

            // Already gone: nothing to do, no second cleaning task (FR-014).
            $toCheckOut = $targets->reject(fn (Stay $stay) => $stay->status === StayStatus::DEPARTED);

            if ($toCheckOut->isEmpty()) {
                if ($stayIds === null && ! $stays->contains(fn (Stay $stay) => $stay->status === StayStatus::DEPARTED)) {
                    throw CheckInOutException::for(['stays' => [__('No room of this reservation is checked in.')]]);
                }

                return $this->checkOutResult($reservation, $targets->values(), collect());
            }

            foreach ($toCheckOut as $stay) {
                if ($stay->status !== StayStatus::IN_HOUSE) {
                    $reasons["stays.{$stay->id}.stay_status"][] = __('This room is :status.', ['status' => Words::status($stay->status)]);
                }
            }

            // FR-012a: the last room out may not leave rooms behind that never arrived.
            $leaving = $toCheckOut->modelKeys();
            $stillIn = $stays->filter(fn (Stay $stay) => $stay->status === StayStatus::IN_HOUSE && ! in_array($stay->id, $leaving, true));
            $waiting = $stays->filter(fn (Stay $stay) => $stay->status === StayStatus::EXPECTED && $stay->isLive());

            if ($stillIn->isEmpty() && $waiting->isNotEmpty()) {
                $list = $waiting->map(fn (Stay $stay) => trim($reservation->reservation_id.' '.($stay->reservationRoom?->roomType?->name ?? '').' ('.($stay->reservationRoom?->room?->room_number ?? __('words.unassigned')).')'))->implode(', ');
                $reasons['stays.expected'][] = __('Cancel the rooms that did not arrive first: :rooms.', ['rooms' => $list]);
            }

            $times = [];

            foreach ($toCheckOut as $stay) {
                $times[$stay->id] = $this->resolveTime($at, $hotel, $stay->checked_in_at ? CarbonImmutable::parse($stay->checked_in_at) : null, 'checked_out_at', $reasons);
            }

            if ($reasons !== []) {
                throw CheckInOutException::for($reasons, $this->firstMessage($reasons));
            }

            $rooms = $this->lockRooms($toCheckOut->pluck('room_id')->filter()->all());
            $tasks = collect();

            foreach ($toCheckOut as $stay) {
                $this->withEnteredAt($stay, $at, fn () => $this->stays->checkOut($stay, $times[$stay->id], $hotel->timezone));

                $room = $rooms->get($stay->room_id);

                if (! $room) {
                    continue;
                }

                ReservationCreator::syncRoomOccupancy([$room->id]);
                $room->refresh();

                $tasks->push($this->housekeeping->roomVacated($room, $stay, $hotel));
            }

            // The locked instances, updated above.
            if (ReservationLifecycle::isEmptied($stays)) {
                $reservation->update(['status' => ReservationStatus::CHECKED_OUT]);
                $bookings = $this->bookings->end($reservation, BookingEndCause::EARLY_CHECK_OUT);
            }

            return $this->checkOutResult($reservation, $stayIds === null ? $toCheckOut->values() : $targets->values(), $tasks, $bookings ?? null);
        });
    }

    /**
     * @param  array<int, string>  $roomIds
     * @return Collection<string, Room>
     */
    private function lockRooms(array $roomIds): Collection
    {
        return Room::withoutGlobalScope('hotel')
            ->whereIn('id', array_values(array_unique($roomIds)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * The actual time of the action: now, or an earlier time today in the
     * hotel's timezone (FR-010a). A bad time adds a reason under `$field`.
     *
     * @param  array<string, list<string>>  $reasons
     */
    private function resolveTime(?string $given, Hotel $hotel, ?CarbonImmutable $notBefore, string $field, array &$reasons): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if ($given === null || $given === '') {
            return $now;
        }

        try {
            $time = CarbonImmutable::parse($given, $hotel->timezone);
        } catch (Throwable) {
            $reasons[$field] = [__('The time is not a valid date and time.')];

            return $now;
        }

        if ($time->setTimezone($hotel->timezone)->toDateString() !== $this->today($hotel) || $time->greaterThan($now)) {
            $reasons[$field] = [__('The time must be today (hotel time) and not in the future.')];
        } elseif ($notBefore && $time->lessThan($notBefore)) {
            $reasons[$field] = [__('The check-out time cannot be before the check-in time.')];
        }

        return $time;
    }

    /**
     * Runs the stay's status change with `entered_at` on its audit row when
     * the desk gave an earlier actual time, so one row shows both (R17).
     */
    private function withEnteredAt(Stay $stay, ?string $given, callable $change): void
    {
        $stay->auditExtras = $given ? ['entered_at' => CarbonImmutable::now()] : [];

        try {
            $change();
        } finally {
            $stay->auditExtras = [];
        }
    }

    private function someoneElseIn(Room $room, Stay $stay): bool
    {
        return Stay::withoutGlobalScope('hotel')
            ->where('room_id', $room->id)
            ->where('status', StayStatus::IN_HOUSE)
            ->where('id', '!=', $stay->id)
            ->exists();
    }

    private function today(Hotel $hotel): string
    {
        return CarbonImmutable::now($hotel->timezone)->toDateString();
    }

    /**
     * @return Collection<int, Stay>
     */
    private function liveStays(Reservation $reservation): Collection
    {
        return Stay::withoutGlobalScope('hotel')
            ->where('reservation_id', $reservation->id)
            ->where('status', '!=', StayStatus::CANCELLED->value)
            ->get();
    }

    /**
     * @param  array<string, list<string>>  $reasons
     */
    private function firstMessage(array $reasons): string
    {
        return collect($reasons)->flatten()->first();
    }

    private function checkInResult(Reservation $reservation, Collection $stays, array $warnings): array
    {
        return [
            'reservation' => $reservation->fresh(),
            'stays' => $this->freshStays($stays),
            'warnings' => $warnings,
        ];
    }

    private function checkOutResult(Reservation $reservation, Collection $stays, Collection $tasks, ?AffectedBookings $bookings = null): array
    {
        return [
            'reservation' => $reservation->fresh(),
            'stays' => $this->freshStays($stays),
            'cleaning_tasks' => $tasks,
            'activity_bookings' => $bookings ?? new AffectedBookings,
        ];
    }

    /**
     * @return Collection<int, Stay>
     */
    private function freshStays(Collection $stays): Collection
    {
        return Stay::withoutGlobalScope('hotel')
            ->whereIn('id', $stays->pluck('id'))
            ->with(['guest', 'reservation', 'reservationRoom.roomType', 'room'])
            ->get()
            ->values();
    }
}
