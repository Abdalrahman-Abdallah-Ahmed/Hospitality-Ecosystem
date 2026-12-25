<?php

use App\Models\Stay;
use App\Support\Audit\EventLogger;
use App\Support\Stays\RoomOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/** Puts a stay in its room from one moment to another. */
function roStay(Stay $stay, string $in, ?string $out = null): Stay
{
    $stay->forceFill(['checked_in_at' => Carbon::parse($in), 'checked_out_at' => $out ? Carbon::parse($out) : null])->saveQuietly();

    return $stay;
}

/** Records a move as RoomAssignmentService does, and applies it. */
function roMove(Stay $stay, $from, $to, string $at): void
{
    Carbon::setTestNow($at);
    $stay->forceFill(['room_id' => $to->id])->saveQuietly();
    EventLogger::record($stay, 'room_moved', changes: ['from_room' => $from->room_number, 'to_room' => $to->room_number]);
    Carbon::setTestNow();
}

function roOccupancy($hotel): RoomOccupancy
{
    return RoomOccupancy::forPeriod($hotel, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));
}

it('gives a room to the stay that was there at that moment, and to nobody outside it', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    [$first] = fdStays(fdBook($hotel, $type, [$rooms[0]->id]));
    [$second] = fdStays(fdBook($hotel, $type, [null], ['arrival_date' => now()->addDays(10)->toDateString(), 'departure_date' => now()->addDays(12)->toDateString()]));
    $second->forceFill(['room_id' => $rooms[0]->id])->saveQuietly();
    roStay($first, '2026-09-02 14:00', '2026-09-04 11:00');
    roStay($second, '2026-09-04 15:00');
    $number = $rooms[0]->room_number;
    $occupancy = roOccupancy($hotel);
    $who = fn (string $at) => $occupancy->stayIn($number, Carbon::parse($at))?->id;

    expect($who('2026-09-02 13:00'))->toBeNull()
        ->and($who('2026-09-03 09:00'))->toBe($first->id)
        ->and($who('2026-09-04 12:00'))->toBeNull()
        ->and($who('2026-09-04 16:00'))->toBe($second->id)
        ->and($who('2026-09-25 16:00'))->toBe($second->id);
});

it('gives nobody when two stays fit the same room and moment', function () {
    [$hotel, $type, $rooms] = fdHotel(2);
    [$first] = fdStays(fdBook($hotel, $type, [$rooms[0]->id]));
    [$second] = fdStays(fdBook($hotel, $type, [$rooms[1]->id]));
    $second->forceFill(['room_id' => $rooms[0]->id])->saveQuietly();
    roStay($first, '2026-09-02 14:00');
    roStay($second, '2026-09-02 14:00');

    expect(roOccupancy($hotel)->stayIn($rooms[0]->room_number, Carbon::parse('2026-09-03 09:00')))->toBeNull();
});

it('follows a guest through room moves', function () {
    [$hotel, $type, $rooms] = fdHotel(3);
    [$stay] = fdStays(fdBook($hotel, $type, [$rooms[0]->id]));
    roStay($stay, '2026-09-02 14:00');
    roMove($stay, $rooms[0], $rooms[1], '2026-09-03 10:00');
    roMove($stay, $rooms[1], $rooms[2], '2026-09-05 10:00');
    $occupancy = roOccupancy($hotel);
    $room = fn (string $at) => $occupancy->roomNumberAt($stay->fresh(), Carbon::parse($at));

    expect($room('2026-09-02 20:00'))->toBe($rooms[0]->room_number)
        ->and($room('2026-09-04 20:00'))->toBe($rooms[1]->room_number)
        ->and($room('2026-09-06 20:00'))->toBe($rooms[2]->room_number)
        ->and($occupancy->roomIdAt($stay->fresh(), Carbon::parse('2026-09-04 20:00')))->toBe($rooms[1]->id)
        ->and($occupancy->stayIn($rooms[0]->room_number, Carbon::parse('2026-09-02 20:00'))?->id)->toBe($stay->id)
        ->and($occupancy->stayIn($rooms[0]->room_number, Carbon::parse('2026-09-04 20:00')))->toBeNull();
});

it('compares moments, not wall clocks, for a hotel that is not in UTC', function () {
    [$hotel, $type, $rooms] = fdHotel(2, 'Asia/Riyadh');   // three hours ahead
    [$stay] = fdStays(fdBook($hotel, $type, [$rooms[0]->id]));
    roStay($stay, '2026-09-02 11:00', '2026-09-04 08:00');   // 14:00 to 11:00 at the hotel
    roMove($stay, $rooms[0], $rooms[1], '2026-09-03 07:00');   // 10:00 at the hotel
    $at = fn (string $local) => CarbonImmutable::parse($local, 'Asia/Riyadh');
    $who = fn (string $room, string $local) => RoomOccupancy::forPeriod($hotel, $at($local), $at($local))->stayIn($room, $at($local))?->id;
    [$old, $new] = [$rooms[0]->room_number, $rooms[1]->room_number];

    expect($who($old, '2026-09-02 13:59'))->toBeNull()
        ->and($who($old, '2026-09-02 14:01'))->toBe($stay->id)
        ->and($who($old, '2026-09-03 09:59'))->toBe($stay->id)
        ->and($who($new, '2026-09-03 10:01'))->toBe($stay->id)
        ->and($who($new, '2026-09-04 10:59'))->toBe($stay->id)
        ->and($who($new, '2026-09-04 11:01'))->toBeNull()
        ->and(RoomOccupancy::roomOf($stay, $at('2026-09-03 09:59')))->toBe($rooms[0]->id)
        ->and(RoomOccupancy::roomOf($stay, $at('2026-09-03 10:01')))->toBe($rooms[1]->id)
        ->and(RoomOccupancy::roomOf($stay, $at('2026-09-04 11:01')))->toBeNull();
});

it('never matches a stay of another hotel', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    [$other, $otherType, $otherRooms] = fdHotel(1);
    [$stay] = fdStays(fdBook($other, $otherType, [$otherRooms[0]->id]));
    roStay($stay, '2026-09-02 14:00');

    expect(roOccupancy($hotel)->stayIn($otherRooms[0]->room_number, Carbon::parse('2026-09-03')))->toBeNull();
});
