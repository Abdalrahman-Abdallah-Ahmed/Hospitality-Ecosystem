<?php

use App\Enums\Permission;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
 * SPEC-083 FR-034: every record type an AI write can change has a readable
 * history, so any entry in the AI activity list can be followed to it.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('reads the history of bookings, rooms and room types', function () {
    $s = aatSeed();
    $room = Room::withoutGlobalScope('hotel')->where('hotel_id', $s['hotel']->id)->firstOrFail();
    $room->update(['floor' => '7']);

    foreach ([
        "booking/{$s['booking']->id}" => 'booking.created',
        "room/{$room->id}" => 'room.updated',
        "room-type/{$s['type']->id}" => 'room_type.created',
    ] as $path => $eventType) {
        $events = cmaRequest($this, $s['admin'], 'GET', "/api/history/{$path}")->assertOk()->json('body.data');

        expect(collect($events)->pluck('event_type'))->toContain($eventType);
    }
});

it('keeps a deleted guest memory\'s history readable, without its content', function () {
    $hotel = cmaHotel();
    $memory = cmaMemory(gsGuest($hotel), ['content' => 'Allergic to nuts, keep secret']);
    $id = $memory->id;
    $memory->delete();

    $response = cmaRequest($this, cmaAdmin($hotel), 'GET', "/api/history/guest-memory/{$id}")->assertOk();

    expect(collect($response->json('body.data'))->pluck('event_type')->all())->toBe(['guest_memory.deleted', 'guest_memory.created'])
        ->and($response->getContent())->not->toContain('Allergic');
});

it('hides another hotel\'s guest memory history, and unknown ids', function () {
    $hotelA = cmaHotel();
    $hotelB = cmaHotel();
    $memoryB = cmaMemory(gsGuest($hotelB));

    cmaRequest($this, cmaAdmin($hotelA), 'GET', "/api/history/guest-memory/{$memoryB->id}")->assertNotFound();
    cmaRequest($this, cmaAdmin($hotelA), 'GET', '/api/history/guest-memory/'.Str::uuid())->assertNotFound();
});

it('reads a record\'s history from the same rows as the activity log (spec 050)', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $guest = gsGuest($hotel);
    $this->actingAs($admin);
    $this->travel(1)->seconds();
    $guest->update(['first_name' => 'Nour']);

    $history = cmaRequest($this, $admin, 'GET', "/api/history/guest/{$guest->id}")->assertOk()->json('body.data.0');
    $logged = cmaRequest($this, $admin, 'GET', "/api/event-log?subject_type=guest&subject_id={$guest->id}")->assertOk()->json('body.data.0');

    expect($history['id'])->toBe($logged['id'])
        ->and(array_keys($history))->toBe(['id', 'hotel_id', 'event_type', 'subject_type', 'subject_id', 'actor_type', 'actor_id', 'actor_kind', 'changes', 'context', 'evidence_level', 'reason', 'labels', 'occurred_at', 'actor', 'created_at', 'updated_at']);

    $employee = cmaEmployee($hotel, [Permission::HISTORY_VIEW]);
    cmaRequest($this, $employee, 'GET', "/api/history/guest/{$guest->id}")->assertOk();
    cmaRequest($this, $employee, 'GET', '/api/event-log')->assertForbidden();
});

it('has no history page for the types only the activity log names (spec 050)', function (string $slug) {
    cmaRequest($this, cmaAdmin(cmaHotel()), 'GET', "/api/history/{$slug}/".Str::uuid())->assertNotFound();
})->with(['user', 'team', 'hotel', 'hotel-policy', 'task-category']);
