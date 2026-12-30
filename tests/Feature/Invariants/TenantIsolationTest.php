<?php

use App\Ai\Tools\CheckInTool;
use App\Ai\Tools\CreateGuestServiceRequestTool;
use App\Ai\Tools\GetAvailabilityTool;
use App\Ai\Tools\GetGuestAvailabilityTool;
use App\Ai\Tools\GetStaysTool;
use App\Ai\Tools\RequestRoomChangeTool;
use App\Enums\UserRole;
use App\Jobs\CreateAiInsightsJob;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\KnowledgeDocument;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationImport;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Stay;
use App\Models\Task;
use App\Models\User;
use App\Services\BookingCancellationService;
use App\Services\HousekeepingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\Request as ToolRequest;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('never leaks another hotel\'s rows for every tenant-owned model', function (string $modelClass, Closure $factory) {
    $hotelA = makeHotel();
    $hotelB = makeHotel();

    $rowA = $factory($hotelA);
    $rowB = $factory($hotelB);

    TenantContext::runForHotel($hotelA->id, function () use ($modelClass, $rowA, $rowB) {
        $ids = $modelClass::query()->pluck('id');

        expect($ids)->toContain($rowA->id);
        expect($ids)->not->toContain($rowB->id);
    });

    // The row genuinely still exists — it's hidden from hotel A's context,
    // not deleted or corrupted.
    expect($modelClass::withoutGlobalScope('hotel')->find($rowB->id))->not->toBeNull();
})->with(fn () => (function () {
    foreach (tenantOwnedModelFactories() as $modelClass => $factory) {
        yield $modelClass => [$modelClass, $factory];
    }
})());

it('does not carry the tenant of one request into the next', function () {
    [$adminA, $hotelA] = wp5AdminWithHotel();
    [$adminB, $hotelB] = wp5AdminWithHotel();

    $bookingA = wp5Booking($hotelA, ['guest_id' => wp5Recommendation($hotelA)[1]->id]);
    $bookingB = wp5Booking($hotelB, ['guest_id' => wp5Recommendation($hotelB)[1]->id]);

    // TenantContext is process-static. Before ResolveTenant reset it, the
    // second request in a process still had the first one's tenant while
    // resolving its route-model binding, so the same cross-hotel lookup
    // answered 403 or 404 depending only on request order.
    $first = $this->withHeaders(wp5Headers())->actingAs($adminA, 'sanctum')
        ->getJson("/api/booking/{$bookingB->id}");
    $second = $this->withHeaders(wp5Headers())->actingAs($adminB, 'sanctum')
        ->getJson("/api/booking/{$bookingA->id}");

    expect($first->status())->toBe(404)
        ->and($second->status())->toBe($first->status());
});

it('sees nothing at all for a restricted user with no accessible hotel', function () {
    $hotel = makeHotel();
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => roomTypeIdFor($hotel), 'room_number' => '101']);

    $hotellessAdmin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => null]);

    TenantContext::setHotelIds($hotellessAdmin->accessibleHotelIds());

    expect(Room::query()->count())->toBe(0);
});

it('leaves a super admin unrestricted', function () {
    $hotelA = makeHotel();
    $hotelB = makeHotel();
    Room::create(['hotel_id' => $hotelA->id, 'room_type_id' => roomTypeIdFor($hotelA), 'room_number' => '101']);
    Room::create(['hotel_id' => $hotelB->id, 'room_type_id' => roomTypeIdFor($hotelB), 'room_number' => '201']);

    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    expect($superAdmin->accessibleHotelIds())->toBeNull();

    TenantContext::setHotelIds($superAdmin->accessibleHotelIds());

    expect(Room::query()->count())->toBe(2);
});

it('refuses another account\'s owner and admin a hotel\'s own record', function (string $method) {
    $hotel = makeHotel();
    $strangerHotel = makeHotel();
    $owner = adminOfHotel($strangerHotel);
    $owner->update(['hotel_group_id' => $strangerHotel->hotel_group_id, 'group_role' => 'owner']);
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $strangerHotel->id]);

    foreach ([$owner, $admin] as $stranger) {
        spRequest($this, $stranger, $method, "/api/hotel/{$hotel->id}", ['city' => 'Taken'])->assertForbidden();
    }

    expect($hotel->fresh()->city)->not->toBe('Taken');
})->with(['GET', 'PUT', 'PATCH']);

it('never lets one hotel read or change another account\'s settings (spec 039)', function () {
    $hotel = makeHotel();
    $stranger = adminOfHotel(makeHotel());

    spRequest($this, $stranger, 'GET', '/api/settings/hotel/general', headers: ['X-Hotel-Id' => $hotel->id])->assertForbidden();
    spRequest($this, $stranger, 'PATCH', '/api/settings/hotel/general', ['values' => ['language' => 'ar']], ['X-Hotel-Id' => $hotel->id])->assertForbidden();

    expect($hotel->fresh()->settings)->toBe([]);
});

it('gives an account owner every hotel in their account automatically', function () {
    $group = HotelGroup::create(['name' => 'Group', 'slug' => 'group-'.uniqid()]);

    $hotelA = makeHotel();
    $hotelB = makeHotel();
    $hotelA->update(['hotel_group_id' => $group->id]);
    $hotelB->update(['hotel_group_id' => $group->id]);

    Room::create(['hotel_id' => $hotelA->id, 'room_type_id' => roomTypeIdFor($hotelA), 'room_number' => '101']);
    Room::create(['hotel_id' => $hotelB->id, 'room_type_id' => roomTypeIdFor($hotelB), 'room_number' => '201']);

    $director = User::factory()->role(UserRole::ADMIN)->create([
        'hotel_id' => null,
        'hotel_group_id' => $group->id,
        'group_role' => 'owner',
    ]);

    $accessibleIds = $director->accessibleHotelIds();

    expect($accessibleIds)->toContain($hotelA->id, $hotelB->id);

    TenantContext::setHotelIds($accessibleIds);

    expect(Room::query()->count())->toBe(2);
});

it('stamps hotel_id automatically on create when the model omits it', function () {
    $hotel = makeHotel();

    TenantContext::runForHotel($hotel->id, function () use ($hotel) {
        $room = Room::create(['room_number' => '101', 'room_type_id' => roomTypeIdFor($hotel)]);

        expect($room->hotel_id)->toBe($hotel->id);
    });
});

it('does not override an explicitly provided hotel_id on create', function () {
    $hotelA = makeHotel();
    $hotelB = makeHotel();

    TenantContext::runForHotel($hotelA->id, function () use ($hotelB) {
        $room = Room::create(['hotel_id' => $hotelB->id, 'room_type_id' => roomTypeIdFor($hotelB), 'room_number' => '101']);

        expect($room->hotel_id)->toBe($hotelB->id);
    });
});

// Reservation rooms: lines, line filters and cross-hotel references

it('never shows or accepts another hotel\'s room types and rooms on reservation lines', function () {
    $hotelA = makeHotel();
    $hotelB = makeHotel();
    $adminB = User::where('hotel_id', $hotelB->id)->firstOrFail();

    $typeA = roomTypeIdFor($hotelA);
    $roomA = Room::create(['hotel_id' => $hotelA->id, 'room_type_id' => $typeA, 'room_number' => '101']);
    $reservationA = createReservationWithRooms($hotelA, [['room_id' => $roomA->id]]);
    $guestB = Guest::create(['hotel_id' => $hotelB->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);

    // Reading hotel A's reservation (and its lines) is refused.
    $this->withHeaders(wp5Headers())->actingAs($adminB, 'sanctum')
        ->getJson("/api/reservation/{$reservationA->id}")
        ->assertStatus(404);

    // Filtering by hotel A's type or room finds nothing.
    foreach (['room_type_id' => $typeA, 'room_id' => $roomA->id] as $filter => $value) {
        $this->withHeaders(wp5Headers())->actingAs($adminB, 'sanctum')
            ->getJson("/api/reservation?filter[{$filter}]={$value}")
            ->assertOk()
            ->assertJsonCount(0, 'body.data');
    }

    // Booking hotel A's type or room is rejected, with no hint either exists.
    $payload = fn (array $line) => [
        'hotel_id' => $hotelB->id,
        'guest_id' => $guestB->id,
        'reservation_id' => 'RES-'.uniqid(),
        'arrival_date' => '2026-10-01',
        'departure_date' => '2026-10-04',
        'rooms' => [$line],
    ];

    $this->withHeaders(wp5Headers())->actingAs($adminB, 'sanctum')
        ->postJson('/api/reservation', $payload(['room_type_id' => $typeA]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['rooms.0.room_type_id' => 'The selected room type is not available.']);

    $this->withHeaders(wp5Headers())->actingAs($adminB, 'sanctum')
        ->postJson('/api/reservation', $payload(['room_type_id' => roomTypeIdFor($hotelB), 'room_id' => $roomA->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['rooms.0.room_id' => 'The selected room is not available.']);

    expect(ReservationRoom::withoutGlobalScope('hotel')->where('hotel_id', $hotelB->id)->count())->toBe(0);
});

it('never counts or reveals another hotel\'s rooms and bookings in availability', function () {
    $hotelA = avHotel();
    $hotelB = avHotel();
    $typeA = avType($hotelA, 'Deluxe');
    avRooms($hotelA, $typeA, 2);
    $typeB = avType($hotelB, 'Deluxe');
    avRooms($hotelB, $typeB, 9);
    $arrival = now()->addDays(5)->toDateString();
    $departure = now()->addDays(6)->toDateString();
    avBook($hotelB, $typeB, $arrival, $departure, units: 4);

    $lookup = fn (array $extra = []) => $this->withHeaders(wp5Headers())->actingAs(adminOfHotel($hotelA), 'sanctum')
        ->getJson('/api/availability?'.http_build_query(['arrival_date' => $arrival, 'departure_date' => $departure, ...$extra]));

    $lookup()->assertOk()
        ->assertJsonCount(1, 'body.room_types')
        ->assertJsonPath('body.room_types.0.room_type.id', $typeA->id)
        ->assertJsonPath('body.room_types.0.nights.0.total', 2)
        ->assertJsonPath('body.room_types.0.nights.0.booked', 0);

    // Naming hotel B's type is rejected like any unknown id.
    $lookup(['room_type_ids' => [$typeB->id]])
        ->assertStatus(422)
        ->assertJsonPath('message', 'One or more of the selected room types are invalid.');
});

it('never lets an availability AI tool built for one hotel see another hotel\'s room types or bookings', function () {
    $hotelA = avHotel();
    $hotelB = avHotel();
    avRooms($hotelA, avType($hotelA, 'Deluxe'), 1);
    $typeB = avType($hotelB, 'Penthouse');
    avRooms($hotelB, $typeB, 4);
    avBook($hotelB, $typeB, now()->addDays(3)->toDateString(), now()->addDays(4)->toDateString(), units: 2);
    $dates = ['arrival_date' => now()->addDays(3)->toDateString(), 'departure_date' => now()->addDays(4)->toDateString()];

    $admin = (string) (new GetAvailabilityTool($hotelA, adminOfHotel($hotelA)))->handle(new Request($dates));
    $named = (string) (new GetAvailabilityTool($hotelA, adminOfHotel($hotelA)))->handle(new Request([...$dates, 'room_type' => 'Penthouse']));
    $guest = (string) (new GetGuestAvailabilityTool($hotelA))->handle(new Request([...$dates, 'room_type' => 'Penthouse']));

    expect($admin)->not->toContain('Penthouse')->not->toContain($typeB->id)
        ->and(collect(json_decode($admin, true)['room_types'])->pluck('room_type.name')->all())->toBe(['Deluxe'])
        ->and($named)->toBe('This hotel has no room type called "Penthouse".')
        ->and(collect(json_decode($guest, true)['room_types'])->pluck('name')->all())->toBe(['Deluxe']);
});

it('never shows or lets anyone act on another hotel\'s stays', function () {
    [$hotelA, $typeA, [$roomA]] = fdHotel();
    [$hotelB, $typeB, [$roomB]] = fdHotel();
    $reservationB = fdBook($hotelB, $typeB, [$roomB->id]);
    [$stayB] = fdStays($reservationB);
    fdBook($hotelA, $typeA, [$roomA->id]);
    $adminA = adminOfHotel($hotelA);

    // Lists show only the admin's own hotel.
    foreach (['/api/stays/arrivals', '/api/stays'] as $uri) {
        $ids = collect(fdGet($this, $adminA, $uri)->assertOk()->json($uri === '/api/stays' ? 'body.data' : 'body.stays'))->pluck('id');
        expect($ids)->not->toContain($stayB->id);
    }

    // Another hotel's stay or reservation is refused (the same-hotel policy
    // check, like every other resource), and nothing changes.
    fdGet($this, $adminA, "/api/stays/{$stayB->id}")->assertNotFound();
    fdPost($this, $adminA, "/api/stays/{$stayB->id}/check-in")->assertNotFound();
    fdPost($this, $adminA, "/api/stays/{$stayB->id}/check-out")->assertNotFound();
    fdPost($this, $adminA, "/api/reservation/{$reservationB->id}/check-in")->assertNotFound();
    fdPost($this, $adminA, "/api/reservation/{$reservationB->id}/check-out")->assertNotFound();

    // Naming another hotel's room at check-in is refused like an unknown room.
    [$stayA] = fdStays(fdBook($hotelA, $typeA, [null]));
    fdPost($this, $adminA, "/api/stays/{$stayA->id}/check-in", ['room_id' => $roomB->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["stays.{$stayA->id}.room_id" => 'The selected room is not available.']);

    // The Admin AI's tools only ever see their own hotel.
    $tools = [new GetStaysTool($hotelA, $adminA), new CheckInTool($hotelA, $adminA)];
    expect((string) $tools[0]->handle(new ToolRequest(['list' => 'arrivals'])))->not->toContain($reservationB->reservation_id)
        ->and((string) $tools[1]->handle(new ToolRequest(['reservation_id' => $reservationB->reservation_id])))->toBe('This hotel has no reservation with that code.');

    expect($stayB->fresh()->status->value)->toBe('expected');
});

it('keeps one hotel out of another hotel housekeeping and maintenance (FR-034)', function () {
    [$hotelA, $roomA, $cleaningA] = hkVacatedRoom($this);
    [$hotelB, $roomB, $cleaningB] = hkVacatedRoom($this);
    $adminA = adminOfHotel($hotelA);

    // Another hotel's room or task cannot be acted on.
    hkPut($this, $adminA, "/api/room/{$roomB->id}/housekeeping-status", ['housekeeping_status' => 'clean', 'reason' => 'x'])->assertNotFound();
    fdPost($this, $adminA, "/api/room/{$roomB->id}/out-of-order", ['reason' => 'x'])->assertNotFound();
    hkPatch($this, $adminA, "/api/room/{$roomB->id}/out-of-order", ['reason' => 'x'])->assertNotFound();
    fdPost($this, $adminA, "/api/room/{$roomB->id}/return-to-service")->assertNotFound();
    fdPost($this, $adminA, "/api/task/{$cleaningB->id}/inspection", ['result' => 'pass'])->assertNotFound();
    fdPost($this, $adminA, "/api/task/{$cleaningB->id}/issues", ['description' => 'x'])->assertNotFound();
    fdPost($this, $adminA, "/api/room/{$roomA->id}/out-of-order", ['reason' => 'x', 'task_id' => $cleaningB->id])->assertForbidden();

    // Lists show only the caller's own hotel.
    fdPost($this, adminOfHotel($hotelB), "/api/task/{$cleaningB->id}/issues", ['description' => 'Their leak'])->assertCreated();
    $board = collect(fdGet($this, $adminA, '/api/housekeeping/board')->assertOk()->json('body.rooms'))->pluck('room.id');
    $maintenance = collect(fdGet($this, $adminA, '/api/maintenance/tasks')->assertOk()->json('body.data'))->pluck('room.id');
    expect($board)->toContain($roomA->id)->not->toContain($roomB->id)
        ->and($maintenance)->not->toContain($roomB->id);

    // Settings cannot point at another hotel's teams.
    hkPatch($this, $adminA, '/api/settings/hotel/operations', ['values' => ['maintenance_team_id' => $hotelB->maintenance_team_id]])->assertForbidden();

    // Start of day for one hotel never touches another.
    app(HousekeepingService::class)->startDay($hotelA, now()->toDateString());
    expect($roomB->fresh()->housekeeping_status->value)->toBe('dirty')
        ->and(Task::withoutGlobalScope('hotel')->where('room_id', $roomB->id)->count())->toBe(2);
});

it('keeps one hotel out of another hotel activity availability, bookings and cancellation requests (FR-031)', function () {
    $this->travelTo('2026-10-05 09:00:00');
    $hotelA = avHotel();
    $hotelB = avHotel();
    $adminA = adminOfHotel($hotelA);
    $activityA = abActivity($hotelA, ['daily_capacity' => 5]);
    $activityB = abActivity($hotelB, ['daily_capacity' => 5]);
    abBook($hotelA, $activityA, '2026-10-09', 2);
    $bookingB = abBook($hotelB, $activityB, '2026-10-09', 3);
    app(BookingCancellationService::class)
        ->request($bookingB, Guest::withoutGlobalScope('hotel')->find($bookingB->guest_id), 'B guest');

    fdGet($this, $adminA, "/api/activity/{$activityB->id}/availability?from=2026-10-09")->assertNotFound();
    abPatch($this, $adminA, "/api/booking/{$bookingB->id}", ['notes' => 'x'])->assertNotFound();
    fdPost($this, $adminA, "/api/booking/{$bookingB->id}/cancellation-request/approve")->assertNotFound();
    fdPost($this, $adminA, "/api/booking/{$bookingB->id}/cancellation-request/decline", ['note' => 'x'])->assertNotFound();

    expect(fdGet($this, $adminA, '/api/booking/cancellation-requests')->json('body.data'))->toBe([])
        // A's places never count B's bookings.
        ->and(fdGet($this, $adminA, "/api/activity/{$activityA->id}/availability?from=2026-10-09")->json('body.days.0.booked'))->toBe(2)
        ->and($bookingB->fresh()->notes)->toBeNull()
        ->and($bookingB->fresh()->status->value)->toBe('pending');
});

it('keeps one hotel out of another hotel guest requests and their notices (SPEC-007 FR-037)', function () {
    $whatsApp = gsFakeWhatsApp();
    [$adminA, $hotelA] = gsHotel();
    [$adminB, $hotelB] = gsHotel();
    $guestB = gsGuest($hotelB);
    $reservationB = gsInHouse($hotelB, $guestB);
    gsRunTool(new RequestRoomChangeTool($guestB, $hotelB, $reservationB), ['reason' => 'Noisy']);
    gsRunTool(new CreateGuestServiceRequestTool($guestB, $hotelB, $reservationB), ['kind' => 'maintenance_request', 'title' => 'AC', 'description' => 'Broken']);
    $roomChangeB = Task::withoutGlobalScope('hotel')->where('guest_signal', 'room_change_request')->sole();
    $maintenanceB = Task::withoutGlobalScope('hotel')->where('guest_signal', 'maintenance_request')->sole();
    hkSetTaskStatus($this, $adminB, $maintenanceB, 'cancelled')->assertOk();

    fdGet($this, $adminA, "/api/task/{$roomChangeB->id}")->assertNotFound();
    hkSetTaskStatus($this, $adminA, $roomChangeB, 'completed')->assertNotFound();

    expect(fdGet($this, $adminA, '/api/task?filter[guest_signal]=room_change_request')->assertOk()->json('body.data'))->toBe([])
        ->and(fdGet($this, $adminA, '/api/task?filter[guest_notice_status]=skipped')->assertOk()->json('body.data'))->toBe([])
        ->and($roomChangeB->fresh()->status->value)->toBe('pending')
        ->and($whatsApp->sent)->toBe([]);
});

it('keeps one hotel out of another hotel knowledge documents (SPEC-008 FR-040)', function () {
    knFakeEmbeddings();
    [$adminA] = knHotel();
    [, $hotelB] = knHotel();
    $documentB = knDocument($hotelB, ['title' => 'B house rules']);
    $deletedB = knDocument($hotelB, ['title' => 'B old menu']);
    $deletedB->delete();

    $call = fn (string $method, string $uri, array $payload = []) => knRequest($this, $adminA, $method, $uri, $payload);

    $call('GET', "/api/knowledge-documents/{$documentB->id}")->assertNotFound();
    $call('GET', "/api/knowledge-documents/{$documentB->id}/download")->assertNotFound();
    $call('PUT', "/api/knowledge-documents/{$documentB->id}", ['title' => 'Mine now'])->assertNotFound();
    $call('POST', "/api/knowledge-documents/{$documentB->id}/file")->assertStatus(422);
    $call('GET', "/api/knowledge-documents/{$documentB->id}/text")->assertNotFound();
    $call('PUT', "/api/knowledge-documents/{$documentB->id}/text", ['segments' => [['location' => 'Page 1', 'text' => 'x']]])->assertNotFound();
    $call('DELETE', "/api/knowledge-documents/{$documentB->id}/text")->assertNotFound();
    $call('POST', "/api/knowledge-documents/{$documentB->id}/reindex")->assertNotFound();
    $call('DELETE', "/api/knowledge-documents/{$documentB->id}")->assertNotFound();
    $call('POST', "/api/knowledge-documents/{$deletedB->id}/restore")->assertNotFound();

    expect($call('GET', '/api/knowledge-documents')->assertOk()->json('body.data'))->toBe([])
        ->and($call('GET', '/api/knowledge-documents/deleted')->assertOk()->json('body.data'))->toBe([])
        ->and($documentB->fresh())->title->toBe('B house rules')->deleted_at->toBeNull()
        ->and(KnowledgeDocument::withoutGlobalScope('hotel')->withTrashed()->find($deletedB->id)->trashed())->toBeTrue();
});

it('keeps one hotel out of another hotel recommendation approvals (SPEC-071 FR-039)', function () {
    $hotelA = rapHotel();
    $hotelB = rapHotel();
    [, $reservationB] = rapInHouseStay($hotelB);
    $recommendationB = rapRecommendation($reservationB, rapActivity($hotelB), 'pending_approval');
    $adminA = rapAdmin($hotelA);

    rapRequest($this, $adminA, 'POST', "/api/recommendation/{$recommendationB->id}/approve")->assertNotFound();
    rapRequest($this, $adminA, 'POST', "/api/recommendation/{$recommendationB->id}/reject")->assertNotFound();

    $bulk = rapRequest($this, $adminA, 'POST', '/api/recommendations/decide', ['action' => 'approve', 'ids' => [$recommendationB->id]])->assertOk();

    expect($bulk->json('body.decided'))->toBe([])
        ->and($bulk->json('body.skipped'))->toBe([['id' => $recommendationB->id, 'reason' => 'not_found']])
        ->and(rapRequest($this, $adminA, 'GET', '/api/recommendation?status=pending_approval')->json('body.data'))->toBe([])
        ->and($recommendationB->fresh()->status->value)->toBe('pending_approval');
});

it('keeps one hotel out of another hotel guest contact preferences (SPEC-073 FR-039)', function () {
    $hotelA = rapHotel();
    $hotelB = rapHotel();
    [$guestB] = rapInHouseStay($hotelB);

    rapRequest($this, rapAdmin($hotelA), 'PUT', "/api/guest/{$guestB->id}/contact-preference", ['proactive_opted_out' => true])->assertNotFound();

    expect($guestB->fresh()->proactive_opted_out_at)->toBeNull();
});

it('keeps one hotel out of another hotel guest conversations (SPEC-082 FR-005)', function () {
    $hotelA = cmaHotel();
    $hotelB = cmaHotel();
    $guestB = gsGuest($hotelB);
    $conversationB = cmaGuestConversation($guestB, [['role' => 'user', 'content' => 'Hi from B']]);
    $adminA = cmaAdmin($hotelA);

    expect(cmaRequest($this, $adminA, 'GET', '/api/conversations')->assertOk()->json('body.data'))->toBe([])
        ->and(cmaRequest($this, $adminA, 'GET', "/api/conversations?guest_id={$guestB->id}")->assertOk()->json('body.data'))->toBe([]);

    cmaRequest($this, $adminA, 'GET', "/api/conversations/{$conversationB}")->assertNotFound();
});

it('keeps one hotel out of another hotel AI activity (SPEC-083)', function () {
    $hotelA = cmaHotel();
    $hotelB = cmaHotel();
    aiRunRow($hotelB->id);

    expect(cmaRequest($this, cmaAdmin($hotelA), 'GET', '/api/event-log?actor_kind=ai_agent')->assertOk()->json('body.data'))->toBe([]);
});

it('keeps one hotel out of another hotel guest memories (SPEC-084)', function () {
    $hotelA = cmaHotel();
    $hotelB = cmaHotel();
    $guestB = gsGuest($hotelB);
    $memoryB = cmaMemory($guestB);
    $adminA = cmaAdmin($hotelA);

    cmaRequest($this, $adminA, 'GET', "/api/guest/{$guestB->id}/memories")->assertNotFound();
    cmaRequest($this, $adminA, 'DELETE', "/api/guest/{$guestB->id}/memories/{$memoryB->id}")->assertNotFound();

    expect($memoryB->fresh())->not->toBeNull();
});

it('never shows or attaches another hotel\'s guests on a reservation guest list (SPEC-011 SC-005)', function () {
    [$adminA, $hotelA] = adminWithHotel();
    [, $hotelB] = adminWithHotel();
    $typeA = avType($hotelA, 'Iso');
    avRooms($hotelA, $typeA, 2);
    $guestA = gsGuest($hotelA, ['phone_number' => '+201000000031']);
    $guestB = gsGuest($hotelB, ['phone_number' => '+201000000032']);
    $reservationA = createReservationWithRooms($hotelA, [['room_type_id' => $typeA->id]], ['guest_id' => $guestA->id, 'adults' => 2]);
    $reservationB = createReservationWithRooms($hotelB, [[]], ['guest_id' => $guestB->id]);

    // Attaching hotel B's guest to hotel A's reservation is refused and changes nothing.
    $this->withHeaders(apiHeaders())->actingAs($adminA, 'sanctum')
        ->putJson("/api/reservation/{$reservationA->id}", ['guests' => [
            ['guest_id' => $guestA->id, 'is_primary' => true],
            ['guest_id' => $guestB->id, 'is_primary' => false],
        ]])
        ->assertUnprocessable();

    // Hotel B's reservation and its guest list stay out of reach.
    $this->withHeaders(apiHeaders())->actingAs($adminA, 'sanctum')
        ->getJson("/api/reservation/{$reservationB->id}")
        ->assertNotFound();

    expect(ReservationGuest::withoutGlobalScope('hotel')->where('guest_id', $guestB->id)->exists())->toBeFalse()
        ->and($reservationA->fresh()->guest_id)->toBe($guestA->id);
});

it('never lets another hotel mark or undo a no-show (SPEC-012)', function () {
    [$hotelA] = fdHotel();
    [$hotelB, $typeB, [$roomB]] = fdHotel();
    $reservationB = fdBook($hotelB, $typeB, [$roomB->id]);
    [$stayB] = fdStays($reservationB);
    $adminA = adminOfHotel($hotelA);

    foreach ([
        "/api/reservation/{$reservationB->id}/no-show",
        "/api/reservation/{$reservationB->id}/undo-no-show",
        "/api/stays/{$stayB->id}/no-show",
        "/api/stays/{$stayB->id}/undo-no-show",
    ] as $uri) {
        fdPost($this, $adminA, $uri)->assertNotFound();
    }

    $result = aatCall(aatTool($adminA->fresh(), 'NoShowTool'), ['action' => 'mark', 'reservation_id' => $reservationB->reservation_id]);

    expect($result)->toBe('This hotel has no reservation with that code.')
        ->and($reservationB->fresh()->status->value)->toBe('confirmed')
        ->and($stayB->fresh()->status->value)->toBe('expected');
});

it('keeps one hotel out of another hotel reservation imports and their data (SPEC-100/101)', function () {
    Storage::fake('local');
    [$adminA, $hotelA] = adminWithHotel();
    [$adminB, $hotelB] = adminWithHotel();
    // A number written with its country code and no "+" needs the hotel's country (spec 047).
    $hotelA->update(['country_code' => 'EG']);
    $hotelB->update(['country_code' => 'EG']);
    $guestB = Guest::create(['hotel_id' => $hotelB->id, 'phone_number' => '+201001234567']);
    $reservationB = createReservationWithRooms($hotelB, [[]], ['reservation_id' => 'SHARED-1', 'guest_id' => $guestB->id]);
    $roomB = Room::create(['hotel_id' => $hotelB->id, 'room_type_id' => roomTypeIdFor($hotelB), 'room_number' => '301']);

    $importB = imImport($this, $adminB, imCsv(['guest_phone', 'arrival_date', 'departure_date'], [['+20 100 555 0100', '2026-09-01', '2026-09-04']]));

    // Hotel A's import names hotel B's reference, guest phone and room number.
    $importA = imImport($this, $adminA, imCsv(['reservation_reference', 'guest_phone', 'room_number', 'arrival_date', 'departure_date'], [
        ['SHARED-1', '201001234567', '301', now()->toDateString(), now()->addDays(2)->toDateString()],
    ]));

    $reservationA = Reservation::withoutGlobalScope('hotel')->where('hotel_id', $hotelA->id)->sole();
    expect($importA->imported)->toBe(1)
        ->and($reservationA->guest_id)->not->toBe($guestB->id)
        ->and($reservationA->reservationRooms()->withoutGlobalScope('hotel')->sole()->room_id)->not->toBe($roomB->id)
        ->and($reservationB->fresh()->hotel_id)->toBe($hotelB->id);

    $get = fn (string $uri) => $this->withHeaders(apiHeaders())->actingAs($adminA, 'sanctum')->get($uri, ['Accept' => 'application/json']);

    expect(collect($get('/api/reservation/imports')->assertOk()->json('body.data'))->pluck('id')->all())->toBe([$importA->id]);
    foreach (['', '/rows', '/report'] as $suffix) {
        expect($get("/api/reservation/imports/{$importB->id}{$suffix}")->status())->toBeIn([403, 404]);
    }
});

it('keeps one hotel out of another hotel\'s import uploads (spec 055)', function () {
    Storage::fake('local');
    [$adminA] = adminWithHotel();
    [$adminB, $hotelB] = adminWithHotel();
    $csv = fn () => imCsv(['Rm', 'Category'], [['101', 'DBL']]);
    $typeB = RoomType::resolveFor($hotelB->id, 'Double')->id;

    $a = iuUpload($adminA, 'rooms', $csv())->assertCreated()->json('body');
    $b = iuUpload($adminB, 'rooms', $csv())->assertCreated()->json('body');
    $dbl = ['names' => [['field' => 'room_type', 'name' => 'DBL', 'value' => $typeB]]];
    fdPost($this, $adminB, "/api/imports/{$b['id']}/check", iuOptions($b['screen'], $dbl))->assertOk()->assertJsonPath('body.result.added', 1);

    expect(collect(fdGet($this, $adminA, '/api/imports?kind=rooms')->assertOk()->json('body.data'))->pluck('id')->all())->toBe([$a['id']]);
    fdGet($this, $adminA, "/api/imports/{$b['id']}")->assertNotFound();
    fdPost($this, $adminA, "/api/imports/{$b['id']}/check", iuOptions($b['screen']))->assertNotFound();
    fdPost($this, $adminA, "/api/imports/{$b['id']}/import", iuOptions($b['screen']))->assertNotFound();
    $this->withHeaders(apiHeaders())->actingAs($adminA, 'sanctum')->deleteJson("/api/imports/{$b['id']}")->assertNotFound();

    // Neither Hotel B's types nor what it matched can be used by Hotel A.
    fdPost($this, $adminA, "/api/imports/{$a['id']}/check", iuOptions($a['screen'], $dbl))->assertUnprocessable();
    expect(iuErrors(fdPost($this, $adminA, "/api/imports/{$a['id']}/import", iuOptions($a['screen']))->assertAccepted()))->toBe(['2 room_type'])
        ->and(Room::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps one hotel out of another hotel import previews (016)', function () {
    Storage::fake('local');
    [$adminA] = adminWithHotel();
    [$adminB] = adminWithHotel();
    $csv = fn () => imCsv(['guest_phone', 'arrival_date', 'departure_date'], [['+20 100 555 0100', '2026-09-01', '2026-09-04']]);

    $previewA = imPreview($this, $adminA, $csv())->assertCreated()->json('body.id');
    $previewB = imPreview($this, $adminB, $csv())->assertCreated()->json('body.id');

    $as = fn () => $this->withHeaders(apiHeaders())->actingAs($adminA, 'sanctum');

    expect(collect($as()->getJson('/api/reservation/import-previews')->assertOk()->json('body.data'))->pluck('id')->all())->toBe([$previewA]);
    $as()->getJson("/api/reservation/import-previews/{$previewB}")->assertNotFound();
    $as()->postJson("/api/reservation/import-previews/{$previewB}/confirm", ['header_row' => 1, 'columns' => ['0' => 'guest_phone', '1' => 'arrival_date', '2' => 'departure_date']])->assertNotFound();
    $as()->deleteJson("/api/reservation/import-previews/{$previewB}")->assertNotFound();

    expect(TenantContext::withoutScope(fn () => ReservationImport::count()))->toBe(0);
});

it('suggests each hotel only its own saved import mapping (016)', function () {
    Storage::fake('local');
    [$adminA] = adminWithHotel();
    [$adminB] = adminWithHotel();
    $file = fn () => imCsv(['Ankunft', 'Abreise', 'Handy', 'Notiz'], [['2026-09-01', '2026-09-04', '01001110001', 'x']]);

    $a = imPreview($this, $adminA, $file())->json('body.id');
    imConfirm($this, $adminA, $a, ['header_row' => 1, 'columns' => ['0' => 'arrival_date', '1' => 'departure_date', '2' => 'guest_phone', '3' => 'special_requests']])->assertStatus(202);
    $b = imPreview($this, $adminB, $file())->json('body.id');
    imConfirm($this, $adminB, $b, ['header_row' => 1, 'columns' => ['0' => 'arrival_date', '1' => 'departure_date', '2' => 'guest_external_id', '3' => null]])->assertStatus(202);

    $suggested = fn ($admin) => collect(imPreview($this, $admin, $file())->json('body.columns'))->pluck('suggested_field')->all();

    expect($suggested($adminA))->toBe(['arrival_date', 'departure_date', 'guest_phone', 'special_requests'])
        ->and($suggested($adminB))->toBe(['arrival_date', 'departure_date', 'guest_external_id', null]);
});

it('generates insights for the caller\'s own hotel only (spec 017)', function () {
    Bus::fake();
    $hotelA = makeHotel();
    makeHotel();

    $this->actingAs(adminOfHotel($hotelA))
        ->withHeaders(['X-API-KEY' => 'test-api-key'])
        ->postJson('/api/ai-insights', ['hotel_id' => 'not-this-one'])
        ->assertCreated();

    // The job is handed the caller, and works for the caller's hotel: the
    // request has no way to name another one.
    Bus::assertDispatched(
        CreateAiInsightsJob::class,
        fn ($job) => $job->data['user']->hotel_id === $hotelA->id,
    );
});

it('keeps one account out of another account subscription and orders (spec 034, FR-032)', function () {
    [$ownerA, $accountA] = blAccount();
    [$ownerB, $accountB] = blAccount();
    blActivate($accountA, blPlan('iso'));
    $orderA = $accountA->subscription->fresh()->currentPeriod->order_id;

    blCall($ownerB, 'GET', '/api/subscription')->assertOk()->assertJsonPath('body.id', $accountB->subscription->id);
    blCall($ownerB, 'GET', "/api/subscription/orders/{$orderA}")->assertNotFound();
    expect(blCall($ownerB, 'GET', '/api/subscription/orders')->json('body.data'))->toBe([]);
    blCall($ownerA, 'GET', "/api/subscription/orders/{$orderA}")->assertOk();
});

it('keeps one hotel out of another hotel advisor conversations (spec 043)', function () {
    [$adminA] = wp5AdminWithHotel();
    [$adminB, $hotelB] = wp5AdminWithHotel();

    $insert = function (User $participant, string $hotelId): string {
        $id = (string) Str::uuid7();

        DB::table('agent_conversations')->insert([
            'id' => $id, 'participant_type' => Conversation::participantType($participant), 'participant_id' => $participant->id,
            'hotel_id' => $hotelId, 'channel' => 'web', 'title' => 'Chat '.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    // Hotel B's own admin's chat, and a chat of hotel A's admin that belongs to hotel B.
    $theirs = $insert($adminB, $hotelB->id);
    $sameAdminOtherHotel = $insert($adminA, $hotelB->id);
    $before = DB::table('agent_conversations')->whereIn('id', [$theirs, $sameAdminOtherHotel])->orderBy('id')->get();

    // Hotel B's conversations have something to read.
    foreach ([$theirs, $sameAdminOtherHotel] as $id) {
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid7(), 'conversation_id' => $id, 'participant_type' => Conversation::participantType($adminB), 'participant_id' => $adminB->id,
            'agent' => 'advisor', 'role' => 'user', 'content' => 'HOTEL-B-SECRET '.$id, 'attachments' => '[]', 'tool_calls' => '[]', 'tool_results' => '[]',
            'usage' => '[]', 'meta' => '[]', 'approval_state' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $call = fn (string $method, string $uri, array $payload = []) => $this->withHeaders(wp5Headers())->actingAs($adminA, 'sanctum')->json($method, $uri, $payload);

    expect(json_encode($call('GET', '/api/ai-advisor/conversations')->assertOk()->json('body.data')))->not->toContain($theirs)->not->toContain($sameAdminOtherHotel);

    foreach ([$theirs, $sameAdminOtherHotel] as $id) {
        $call('PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => 'Taken'])->assertNotFound();
        $call('DELETE', "/api/ai-advisor/conversations/{$id}")->assertNotFound();
        $call('GET', "/api/ai-advisor/conversations/{$id}")->assertNotFound();
        $call('POST', '/api/ai-advisor/chat', ['message' => 'Hello', 'conversation_id' => $id])->assertNotFound();
    }

    expect(DB::table('agent_conversations')->whereIn('id', [$theirs, $sameAdminOtherHotel])->orderBy('id')->get())->toEqual($before);

    // Naming hotel B's message as the paging point of hotel A's own conversation reveals nothing of hotel B's.
    $mine = $insert($adminA, $adminA->hotel_id);
    $bMessage = DB::table('agent_conversation_messages')->where('conversation_id', $theirs)->value('id');
    $opened = $call('GET', "/api/ai-advisor/conversations/{$mine}?before={$bMessage}")->assertOk();

    expect($opened->getContent())->not->toContain('HOTEL-B-SECRET');
});

it('never matches or changes another hotel guest holding the same phone number (spec 047)', function () {
    [$adminA, $hotelA] = wp5AdminWithHotel();
    [$adminB, $hotelB] = wp5AdminWithHotel();
    $hotelA->update(['country_code' => 'EG']);
    $hotelB->update(['country_code' => 'EG']);

    $theirs = Guest::create(['hotel_id' => $hotelB->id, 'first_name' => 'Theirs', 'phone_number' => '+201121212122']);

    $created = $this->withHeaders(wp5Headers())->actingAs($adminA, 'sanctum')
        ->postJson('/api/guest', ['hotel_id' => $hotelA->id, 'first_name' => 'Ours', 'phone_number' => '01121212122'])
        ->assertCreated();

    expect($created->json('body.id'))->not->toBe($theirs->id)
        ->and($created->json('body.phone_number'))->toBe('+201121212122')
        ->and(Guest::withoutGlobalScope('hotel')->where('phone_number', '+201121212122')->count())->toBe(2)
        ->and($theirs->fresh()->first_name)->toBe('Theirs')
        ->and($theirs->fresh()->hotel_id)->toBe($hotelB->id);

    $ids = collect($this->withHeaders(wp5Headers())->actingAs($adminA, 'sanctum')->getJson('/api/guest?search=01121212122')->assertOk()->json('body.data'))->pluck('id');
    expect($ids)->toContain($created->json('body.id'))->not->toContain($theirs->id);
});

it('keeps one hotel out of another hotel event log, and platform rows out of both (spec 050)', function () {
    $hotelA = cmaHotel();
    $hotelB = cmaHotel();
    $row = ['event_type' => 'guest.created', 'actor_kind' => 'system', 'occurred_at' => now()];
    $other = EventLog::create([...$row, 'hotel_id' => $hotelB->id]);
    $platform = TenantContext::runForHotel(null, fn () => EventLog::create($row));
    $owner = cmaAdmin($hotelA);
    $owner->update(['hotel_group_id' => $hotelA->hotel_group_id, 'group_role' => 'owner']);
    $hotelB->update(['hotel_group_id' => $hotelA->hotel_group_id]);

    $ids = array_column(cmaRequest($this, $owner, 'GET', '/api/event-log?per_page=100')->assertOk()->json('body.data'), 'id');

    expect($ids)->not->toContain($other->id)->not->toContain($platform->id);
});
