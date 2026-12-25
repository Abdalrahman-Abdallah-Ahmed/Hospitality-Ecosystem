<?php

namespace App\Support\Stays;

use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\Stay;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who was in which room at a given moment (spec 049, research R4).
 *
 * A stay keeps only its current room, so a guest who has since moved would be
 * matched to the wrong room. The move history (`stay.room_moved` events, with
 * the room numbers left and entered) gives the room at any earlier moment.
 *
 * forPeriod() loads every stay that overlaps a period once, for questions
 * about many moments; roomOf() answers for one stay. A room is only ever
 * matched to the one stay that fits: none or several means nobody.
 */
class RoomOccupancy
{
    private const MOVED = 'stay.room_moved';

    /** @var array<string, list<array{int, int, ?string}>> by stay id: from, before, room number */
    private array $rooms = [];

    /** @var array<int|string, list<array{int, int, Stay}>> by room number: from, before, stay */
    private array $guests = [];

    /**
     * @param  Collection<int, Stay>  $stays
     * @param  Collection<string, Collection<int, EventLog>>  $moves  by stay id, oldest first
     * @param  array<string, string>  $numbers  room id => room number
     */
    private function __construct(
        private readonly Collection $stays,
        Collection $moves,
        private readonly array $numbers,
    ) {
        foreach ($stays as $stay) {
            $from = $stay->checked_in_at->getTimestamp();

            foreach ($moves->get($stay->id) ?? [] as $move) {
                $before = $move->occurred_at->getTimestamp();
                $this->addSpan($stay, $from, $before, $move->changes['from_room'] ?? null);
                $from = $before;
            }

            // Up to and including the moment of check-out.
            $before = $stay->checked_out_at === null ? PHP_INT_MAX : $stay->checked_out_at->getTimestamp() + 1;
            $this->addSpan($stay, $from, $before, $numbers[$stay->room_id] ?? null);
        }
    }

    public static function forPeriod(Hotel $hotel, CarbonInterface $from, CarbonInterface $to): self
    {
        // Bound as they are: a hotel-local time would be compared as if it were UTC.
        [$from, $to] = [$from->copy()->utc(), $to->copy()->utc()];

        $stays = Stay::withoutGlobalScope('hotel')
            ->select(['id', 'hotel_id', 'guest_id', 'room_id', 'checked_in_at', 'checked_out_at'])
            ->where('hotel_id', $hotel->id)
            ->where('checked_in_at', '<=', $to)
            ->where(fn (Builder $query) => $query->whereNull('checked_out_at')->orWhere('checked_out_at', '>=', $from))
            ->get();

        // A move before the period changes no answer inside it.
        $moves = EventLog::withoutGlobalScope('hotel')
            ->select(['id', 'subject_id', 'changes', 'occurred_at'])
            ->where('hotel_id', $hotel->id)
            ->where('event_type', self::MOVED)
            ->where('occurred_at', '>', $from)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy('subject_id');

        $numbers = Room::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotel->id)
            ->whereNotNull('room_number')
            ->pluck('room_number', 'id')
            ->all();

        return new self($stays, $moves, $numbers);
    }

    /**
     * The id of the room one stay was in at a moment, or null when it was not
     * in the house then.
     */
    public static function roomOf(Stay $stay, CarbonInterface $at): ?string
    {
        if (! $stay->wasInHouseAt($at)) {
            return null;
        }

        $next = EventLog::withoutGlobalScope('hotel')
            ->where('subject_type', $stay->getMorphClass())
            ->where('subject_id', $stay->id)
            ->where('event_type', self::MOVED)
            ->where('occurred_at', '>', $at->copy()->utc())
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->first();

        return $next === null ? $stay->room_id : Room::withoutGlobalScope('hotel')
            ->where('hotel_id', $stay->hotel_id)
            ->where('room_number', $next->changes['from_room'] ?? null)
            ->value('id');
    }

    /**
     * The room number the stay was in at that moment, or null when it was not
     * in the house.
     */
    public function roomNumberAt(Stay $stay, CarbonInterface $at): ?string
    {
        foreach ($this->rooms[$stay->id] ?? [] as [$from, $before, $number]) {
            if ($from <= $at->getTimestamp() && $at->getTimestamp() < $before) {
                return $number;
            }
        }

        return null;
    }

    public function roomIdAt(Stay $stay, CarbonInterface $at): ?string
    {
        $number = $this->roomNumberAt($stay, $at);

        return $number === null ? null : $this->roomId($number);
    }

    /**
     * The one stay in that room number at that moment, or null when there is
     * none or more than one.
     */
    public function stayIn(string $roomNumber, CarbonInterface $at): ?Stay
    {
        $moment = $at->getTimestamp();
        $found = null;

        foreach ($this->guests[$roomNumber] ?? [] as [$from, $before, $stay]) {
            if ($from <= $moment && $moment < $before) {
                if ($found !== null) {
                    return null;
                }
                $found = $stay;
            }
        }

        return $found;
    }

    /**
     * Every stay in the house at that moment.
     *
     * @return Collection<int, Stay>
     */
    public function staysAt(CarbonInterface $at): Collection
    {
        return $this->stays->filter(fn (Stay $stay) => $stay->wasInHouseAt($at))->values();
    }

    /**
     * The hotel's room with that number, or null.
     */
    public function roomId(string $roomNumber): ?string
    {
        $id = array_search($roomNumber, $this->numbers, true);

        return $id === false ? null : $id;
    }

    private function addSpan(Stay $stay, int $from, int $before, ?string $number): void
    {
        $this->rooms[$stay->id][] = [$from, $before, $number];

        if ($number !== null) {
            $this->guests[$number][] = [$from, $before, $stay];
        }
    }
}
