<?php

namespace App\Support\Reservations;

use App\Enums\ActorKind;
use App\Enums\ReservationStatus;
use App\Enums\RoomRefusal;
use App\Enums\StayStatus;
use App\Exceptions\RoomRefusedException;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Stay;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Words;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The rules for a reservation's room lines, shared by every way a
 * reservation is written (staff API, Admin AI tool, import), so none of them
 * can skip one. Pure checks and planning: it reads, validates and says what
 * to change, and ReservationCreator does the writing inside its transaction.
 *
 * Every lookup names the hotel explicitly instead of relying on the tenant
 * scope, because queued and AI callers run with no tenant context.
 * Failures are ValidationExceptions keyed `rooms` or `rooms.{i}.{field}`,
 * where {i} is the item's index in the request.
 */
class ReservationRoomSync
{
    public const MAX_UNITS = 50;

    /**
     * Turns request items (`room_type_id`, `quantity`, `room_id`) into one unit
     * per room. Each unit keeps the index of the item it came from, for error
     * keys.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{index: int, room_type_id: mixed, room_id: mixed}>
     */
    public static function expand(array $items): array
    {
        $units = [];

        foreach (self::normalize($items) as $index => $item) {
            $quantity = $item['quantity'] ?? 1;

            if (! is_int($quantity) && ! ctype_digit((string) $quantity) || (int) $quantity < 1 || (int) $quantity > self::MAX_UNITS) {
                self::fail("rooms.{$index}.quantity", __('The quantity must be between 1 and :max.', ['max' => self::MAX_UNITS]));
            }

            $quantity = (int) $quantity;
            $roomId = $item['room_id'] ?? null;

            if ($roomId !== null && $quantity > 1) {
                self::fail("rooms.{$index}.room_id", __('A physical room can only be set on a line with a quantity of 1.'));
            }

            for ($i = 0; $i < $quantity; $i++) {
                $units[] = ['index' => $index, 'room_type_id' => $item['room_type_id'] ?? null, 'room_id' => $roomId];
            }
        }

        return $units;
    }

    /**
     * New lines may only use an active, live room type of the hotel, and a
     * room of that hotel and that type. The import passes `$allowInactive`:
     * a legacy row is recorded against the type its room already has, even
     * one the hotel has since deactivated.
     *
     * @param  array<int, array{index: int, room_type_id: mixed, room_id: mixed}>  $units
     */
    public static function validateNewUnits(string $hotelId, array $units, bool $allowInactive = false): void
    {
        if ($units === []) {
            self::fail('rooms', __('A reservation needs at least one room.'));
        }

        self::assertUnitCount(count($units));

        $typeIds = collect($units)->pluck('room_type_id')->filter(fn ($id) => self::isUuid($id))->unique();
        $types = RoomType::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotelId)
            ->when(! $allowInactive, fn ($query) => $query->where('is_active', true))
            ->whereIn('id', $typeIds)
            ->pluck('id')
            ->all();

        foreach ($units as $unit) {
            if (! in_array($unit['room_type_id'], $types, true)) {
                self::fail("rooms.{$unit['index']}.room_type_id", __('The selected room type is not available.'));
            }

            if ($unit['room_id'] !== null) {
                self::assertRoomFits($hotelId, $unit['room_id'], $unit['room_type_id'], "rooms.{$unit['index']}.room_id");
            }
        }

        self::assertNoDuplicateRooms(collect($units)->mapWithKeys(fn ($unit) => [$unit['index'] => $unit['room_id']])->all());
    }

    /**
     * Plans an update of the lines from the desired list of live lines.
     * Items with `id` keep that line (optionally moving its room); items
     * without are new lines; live lines left out are cancelled. What is
     * allowed depends on the reservation's status before this update.
     *
     * `$reactivating` is a cancelled reservation brought back in the same
     * request. All its lines are cancelled then, so an item with `id` may
     * name any of the reservation's lines and reinstates it, items without
     * `id` are new lines, and lines left out simply stay cancelled.
     *
     * `$upgradeLineIds` are lines RoomAssignmentService has cleared to take a
     * room of another type (spec 020 FR-015); the general edit passes none.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<string>  $upgradeLineIds
     * @return array{moves: array<string, string|null>, create: array<int, array{index: int, room_type_id: mixed, room_id: mixed}>, cancel: Collection<int, ReservationRoom>, reinstate: array<int, string>}
     */
    public static function diff(Reservation $reservation, array $items, ReservationStatus $statusBefore, bool $reactivating = false, array $upgradeLineIds = []): array
    {
        if (! $reactivating && in_array($statusBefore, [ReservationStatus::CHECKED_OUT, ReservationStatus::CANCELLED], true)) {
            self::fail('rooms', __('Rooms cannot be changed on a :status reservation.', ['status' => Words::status($statusBefore)]));
        }

        $checkedIn = ! $reactivating && $statusBefore === ReservationStatus::CHECKED_IN;
        $live = $reactivating
            ? $reservation->reservationRooms()->get()->keyBy('id')
            : $reservation->reservationRooms()->active()->get()->keyBy('id');

        $moves = [];
        $kept = [];
        $newItems = [];

        foreach (self::normalize($items) as $index => $item) {
            $lineId = $item['id'] ?? null;

            if ($lineId === null) {
                if ($checkedIn) {
                    self::fail('rooms', __('Rooms cannot be added to a checked-in reservation; only room moves are allowed.'));
                }

                $newItems[$index] = $item;

                continue;
            }

            $line = $live->get($lineId);

            if (! $line || isset($kept[$lineId])) {
                self::fail("rooms.{$index}.id", __('The selected room line is not a live line of this reservation.'));
            }

            $kept[$lineId] = $index;

            if (isset($item['room_type_id']) && $item['room_type_id'] !== $line->room_type_id) {
                self::fail("rooms.{$index}.room_type_id", __("A line's room type cannot be changed; cancel the line and add a new one."));
            }

            if (! array_key_exists('room_id', $item) || $item['room_id'] === $line->room_id) {
                continue;
            }

            if ($item['room_id'] === null) {
                if ($checkedIn) {
                    self::fail("rooms.{$index}.room_id", __("A checked-in guest's room can be changed but not cleared."));
                }
            } else {
                self::assertRoomFits($reservation->hotel_id, $item['room_id'], in_array($lineId, $upgradeLineIds, true) ? null : $line->room_type_id, "rooms.{$index}.room_id");
            }

            $moves[$lineId] = $item['room_id'];
        }

        $cancel = $reactivating
            ? collect()
            : $live->reject(fn (ReservationRoom $line) => isset($kept[$line->id]))->values();

        // A checked-in reservation may drop a room whose guest never arrived
        // (FR-012a asks staff to, before the last room checks out); a room
        // someone has checked into stays on it (FR-021).
        if ($checkedIn && $cancel->contains(fn (ReservationRoom $line) => self::hasArrived($line))) {
            self::fail('rooms', __('Rooms cannot be removed from a checked-in reservation once their guests have checked in; only room moves are allowed.'));
        }

        // Expand the new items with their original request indexes.
        $create = [];
        foreach ($newItems as $index => $item) {
            foreach (self::expand([$item]) as $unit) {
                $create[] = [...$unit, 'index' => $index];
            }
        }

        $resultingCount = count($kept) + count($create);

        if ($resultingCount === 0) {
            self::fail('rooms', __('A reservation needs at least one room; cancel the reservation instead.'));
        }

        self::assertUnitCount($resultingCount);

        if ($create !== []) {
            self::validateNewUnits($reservation->hotel_id, $create);
        }

        // Every room the lines will hold afterwards, keyed by request index.
        $finalRooms = [];
        foreach ($kept as $lineId => $index) {
            $finalRooms[$index] = array_key_exists($lineId, $moves) ? $moves[$lineId] : $live[$lineId]->room_id;
        }
        foreach ($create as $unit) {
            $finalRooms[] = $unit['room_id'];
        }
        self::assertNoDuplicateRooms($finalRooms);

        return [
            'moves' => $moves,
            'create' => $create,
            'cancel' => $cancel,
            'reinstate' => $reactivating ? array_keys($kept) : [],
        ];
    }

    /**
     * The party must fit the rooms as a whole: everyone within the combined
     * maximum occupancy, adults within the combined adult capacity. Staff may
     * override on purpose; an AI actor never can. Returns whether an override
     * was used, so the caller can audit it.
     *
     * @param  Collection<int, RoomType>  $lineTypes  one entry per live line
     */
    public static function assertCapacity(int $adults, int $children, Collection $lineTypes, bool $override): bool
    {
        $maxOccupancy = $lineTypes->sum('max_occupancy');
        $adultCapacity = $lineTypes->sum('adult_capacity');

        if ($adults + $children <= $maxOccupancy && $adults <= $adultCapacity) {
            return false;
        }

        if ($override && EventLogger::currentActorKind() !== ActorKind::AI_AGENT) {
            return true;
        }

        throw RoomRefusedException::because('rooms', RoomRefusal::PARTY_TOO_LARGE, [
            'adults' => $adults,
            'children' => $children,
            'max_occupancy' => $maxOccupancy,
            'adult_capacity' => $adultCapacity,
        ]);
    }

    public static function assertUnitCount(int $count): void
    {
        if ($count > self::MAX_UNITS) {
            self::fail('rooms', trans_choice('A reservation can hold at most :count rooms.', self::MAX_UNITS));
        }
    }

    private static function hasArrived(ReservationRoom $line): bool
    {
        return Stay::withoutGlobalScope('hotel')
            ->where('reservation_room_id', $line->id)
            ->whereIn('status', [StayStatus::IN_HOUSE, StayStatus::DEPARTED])
            ->exists();
    }

    private static function assertRoomFits(string $hotelId, mixed $roomId, mixed $roomTypeId, string $key): void
    {
        $room = self::isUuid($roomId)
            ? Room::withoutGlobalScope('hotel')->where('hotel_id', $hotelId)->find($roomId)
            : null;

        if (! $room) {
            self::fail($key, __('The selected room is not available.'));
        }

        if ($roomTypeId !== null && $room->room_type_id !== $roomTypeId) {
            self::fail($key, __("Room :room is not of the line's room type.", ['room' => $room->room_number]));
        }
    }

    /**
     * @param  array<int, mixed>  $roomIdsByIndex
     */
    private static function assertNoDuplicateRooms(array $roomIdsByIndex): void
    {
        $seen = [];

        foreach ($roomIdsByIndex as $index => $roomId) {
            if ($roomId === null) {
                continue;
            }

            if (isset($seen[$roomId])) {
                self::fail("rooms.{$index}.room_id", __('The same room cannot be on two lines of one reservation.'));
            }

            $seen[$roomId] = true;
        }
    }

    /**
     * Request items with their ids lowercased. Postgres hands uuids back in
     * lowercase and lines, types and rooms are compared as strings, so a
     * valid uppercase id from a client would otherwise never match.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function normalize(array $items): array
    {
        return array_map(function ($item) {
            $item = (array) $item;

            foreach (['id', 'room_type_id', 'room_id'] as $key) {
                if (isset($item[$key]) && is_string($item[$key])) {
                    $item[$key] = strtolower($item[$key]);
                }
            }

            return $item;
        }, array_values($items));
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }

    private static function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
