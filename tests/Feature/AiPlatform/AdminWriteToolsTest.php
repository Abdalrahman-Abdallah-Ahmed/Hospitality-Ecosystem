<?php

use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\CancelReservationTool;
use App\Enums\Permission;
use App\Enums\ReservationStatus;
use App\Enums\UserRole;
use App\Jobs\SyncKnowledgeChunksJob;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\KnowledgeBaseArticle;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Task;
use App\Models\User;
use App\Services\BookingCancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request;

/*
 * SPEC-055 User Stories 2, 3 and 6 (writes): the Admin AI changes records
 * through the same operations as the staff screens, all or nothing, never
 * overriding a safety check, never duplicating a record it can recognise,
 * and always saying what changed (FR-009–FR-015, FR-022).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
    Queue::fake();
});

/**
 * A successful write says what changed and which records (FR-015).
 */
function aatExpectDone(mixed $result): array
{
    expect($result)->toBeArray()
        ->and($result['ok'] ?? null)->toBeTrue()
        ->and($result['ids'] ?? [])->not->toBeEmpty()
        ->and($result['changed'] ?? [])->not->toBeEmpty();

    return $result;
}

it('assigns rooms to a two-room reservation in one call, then changes and removes one', function () {
    $s = aatSeed();
    $reservation = aatReservation($s['hotel'], $s['type'], [null, null]);
    $tool = aatTool($s['admin'], 'AssignRoomsTool');

    aatExpectDone(aatCall($tool, ['code' => $reservation->reservation_id, 'assignments' => [['room_number' => '101'], ['room_number' => '102']]]));

    $rooms = fn () => $reservation->reservationRooms()->active()->with('room')->get()->map(fn (ReservationRoom $line) => $line->room?->room_number)->sort()->values()->all();

    expect($rooms())->toBe(['101', '102']);

    $line101 = $reservation->reservationRooms()->whereHas('room', fn ($room) => $room->where('room_number', '101'))->first();

    aatExpectDone(aatCall($tool, ['code' => $reservation->reservation_id, 'assignments' => [['line_id' => $line101->id, 'room_number' => '103']]]));
    expect($rooms())->toBe(['102', '103']);

    aatExpectDone(aatCall($tool, ['code' => $reservation->reservation_id, 'assignments' => [['line_id' => $line101->id, 'room_number' => null]]]));
    expect($rooms())->toBe([null, '102']);
});

it('assigns all the rooms in a call or none of them (FR-013)', function () {
    $s = aatSeed();
    avRooms($s['hotel'], $s['type'], 2);
    aatRoom($s['hotel'], avType($s['hotel'], 'Suite'), '501');
    $reservation = aatReservation($s['hotel'], $s['type'], [null, null]);

    // The first assignment is fine; the second breaks a rule.
    $result = aatCall(aatTool($s['admin'], 'AssignRoomsTool'), [
        'code' => $reservation->reservation_id,
        'assignments' => [['room_number' => '101'], ['room_number' => '501']],
    ]);

    expect($result)->toContain("Room 501 is not of the line's room type")
        ->and($result)->toContain('Nothing was changed')
        ->and($reservation->reservationRooms()->whereNotNull('room_id')->count())->toBe(0);
});

it('refuses a room of another type with the assignment rule\'s own words', function () {
    $s = aatSeed();
    $suite = avType($s['hotel'], 'Suite');
    aatRoom($s['hotel'], $suite, '501');

    $result = aatCall(aatTool($s['admin'], 'AssignRoomsTool'), ['code' => $s['code'], 'assignments' => [['room_number' => '501']]]);

    expect($result)->toContain("Room 501 is not of the line's room type")
        ->and($s['reservation']->reservationRooms()->whereNotNull('room_id')->count())->toBe(0);
});

it('assigns rooms for anyone the staff endpoint lets, and names rooms on create only for them (spec 020)', function () {
    $s = aatSeed();
    $reservation = aatReservation($s['hotel'], $s['type'], [null]);

    // reservations.assign_room alone is enough, as on PUT /reservation/{id}/rooms.
    $assigner = aatEmployee($s['hotel'], [Permission::RESERVATIONS_ASSIGN_ROOM]);
    aatExpectDone(aatCall(aatTool($assigner, 'AssignRoomsTool'), ['code' => $reservation->reservation_id, 'assignments' => [['room_number' => '101']]]));

    // Creating with a named room needs it too, as on POST /reservation.
    $creator = aatEmployee($s['hotel'], [Permission::RESERVATIONS_CREATE, Permission::GUESTS_VIEW]);
    $args = [...aatArgs('CreateReservationTool', $s), 'rooms' => [['room_type' => $s['type']->name, 'room_number' => '102']]];

    expect(aatCall(aatTool($creator, 'CreateReservationTool'), $args))->toContain('permission to choose a specific room')
        ->and(Reservation::whereHas('reservationRooms', fn ($line) => $line->where('room_id', $s['rooms']['102']->id))->exists())->toBeFalse();
});

it('moves a guest in the house with the reason, through the same rules as the desk (spec 020 FR-023)', function () {
    $s = aatSeed();
    $reservation = aatReservation($s['hotel'], $s['type'], [$s['rooms']['101']->id]);
    fdPost($this, $s['admin'], "/api/reservation/{$reservation->id}/check-in")->assertOk();
    $tool = aatTool($s['admin'], 'MoveRoomTool');

    expect(aatCall($tool, ['code' => $reservation->reservation_id, 'room_number' => '102', 'reason' => '']))
        ->toContain('needs a reason');

    aatExpectDone(aatCall($tool, ['code' => $reservation->reservation_id, 'room_number' => '102', 'reason' => 'Broken shower']));

    $stay = $reservation->stays()->sole();
    expect($stay->room->room_number)->toBe('102')
        ->and(EventLog::where('event_type', 'stay.room_moved')->where('subject_id', $stay->id)->value('reason'))->toBe('Broken shower');
});

it('refuses a move into a booked room in the rule\'s own words, and never overbooks', function () {
    $s = aatSeed();
    $reservation = aatReservation($s['hotel'], $s['type'], [$s['rooms']['101']->id], ['reservation_id' => 'RES-MOVE']);
    fdPost($this, $s['admin'], "/api/reservation/{$reservation->id}/check-in")->assertOk();
    aatReservation($s['hotel'], $s['type'], [$s['rooms']['102']->id], ['reservation_id' => 'RES-HELD']);

    $result = aatCall(aatTool($s['admin'], 'MoveRoomTool'), ['code' => 'RES-MOVE', 'room_number' => '102', 'reason' => 'Noise']);

    expect($result)->toContain('Room 102 is booked for RES-HELD on overlapping nights')
        ->and($reservation->stays()->sole()->room->room_number)->toBe('101');
});

it('changes a reservation\'s dates and party but has no way to change its status (FR-012)', function () {
    $s = aatSeed();
    $tz = $s['hotel']->timezone;
    $tool = aatTool($s['admin'], 'UpdateReservationTool');

    expect(array_keys($tool->schema(new JsonSchemaTypeFactory)))->not->toContain('status');

    aatExpectDone(aatCall($tool, [
        'code' => $s['code'],
        'departure_date' => now($tz)->addDays(3)->toDateString(),
        'adults' => 2,
        'status' => 'checked_in',
    ]));

    $reservation = $s['reservation']->fresh();

    expect($reservation->departure_date->toDateString())->toBe(now($tz)->addDays(3)->toDateString())
        ->and($reservation->adults)->toBe(2)
        ->and($reservation->status)->toBe(ReservationStatus::CONFIRMED);
});

it('refuses a change that would oversell a room type, and cannot override it', function () {
    $s = aatSeed();

    $result = aatCall(aatTool($s['admin'], 'UpdateReservationTool'), [
        'code' => $s['code'],
        'rooms' => [['room_type' => 'Deluxe', 'quantity' => 5]],
    ]);

    expect($result)->toBeString()
        ->and($result)->toStartWith('Not done:')
        ->and($s['reservation']->reservationRooms()->active()->count())->toBe(1);
});

it('cancels a reservation without deleting it', function () {
    $s = aatSeed();

    aatExpectDone(aatCall(aatTool($s['admin'], 'CancelReservationTool'), ['code' => $s['code']]));

    $reservation = Reservation::withoutGlobalScope('hotel')->withTrashed()->find($s['reservation']->id);

    expect($reservation->status)->toBe(ReservationStatus::CANCELLED)
        ->and($reservation->trashed())->toBeFalse();
});

it('reports a reservation code already on file instead of booking it twice (R9)', function () {
    $s = aatSeed();
    $args = [...aatArgs('CreateReservationTool', $s), 'reservation_code' => $s['code']];

    $result = aatCall(aatTool($s['admin'], 'CreateReservationTool'), $args);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('Already exists')
        ->and(Reservation::withoutGlobalScope('hotel')->where('hotel_id', $s['hotel']->id)->count())->toBe(1);
});

it('updates only the guest fields the admin gave', function () {
    $s = aatSeed();
    $s['guest']->update(['nationality' => 'GB']);

    aatExpectDone(aatCall(aatTool($s['admin'], 'UpdateGuestTool'), ['guest_id' => $s['guest']->id, 'is_vip' => true]));

    expect($s['guest']->fresh())->is_vip->toBeTrue()->nationality->toBe('GB');
});

it('changes only the housekeeping status of an occupied room', function () {
    $s = aatSeed();
    $s['rooms']['101']->update(['status' => 'occupied', 'housekeeping_status' => 'cleaning']);

    aatExpectDone(aatCall(aatTool($s['admin'], 'SetHousekeepingStatusTool'), ['room_number' => '101', 'housekeeping_status' => 'clean']));

    $room = $s['rooms']['101']->fresh();

    expect($room->housekeeping_status->value)->toBe('clean')
        ->and($room->status->value)->toBe('occupied');
});

it('takes a room out of order, updates it and returns it to service', function () {
    $s = aatSeed();

    aatExpectDone(aatCall(aatTool($s['admin'], 'SetRoomOutOfOrderTool'), ['room_number' => '103', 'reason' => 'AC broken', 'expected_end_date' => now()->addDays(2)->toDateString()]));
    expect($s['rooms']['103']->fresh()->status->value)->toBe('out_of_order');

    aatExpectDone(aatCall(aatTool($s['admin'], 'UpdateOutOfOrderTool'), ['room_number' => '103', 'reason' => 'AC compressor']));
    expect($s['rooms']['103']->fresh()->out_of_order_reason)->toBe('AC compressor');

    expect(aatCall(aatTool($s['admin'], 'UpdateOutOfOrderTool'), ['room_number' => '103', 'expected_end_date' => '2001-01-01']))
        ->toContain('cannot be in the past');

    aatExpectDone(aatCall(aatTool($s['admin'], 'ReturnRoomToServiceTool'), ['room_number' => '103']));
    expect($s['rooms']['103']->fresh()->status->value)->toBe('available');
});

it('asks which person is meant instead of picking one, and changes nothing', function () {
    $s = aatSeed();
    User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $s['hotel']->id, 'name' => 'Omar Said']);
    User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $s['hotel']->id, 'name' => 'Omar Khaled']);
    $tool = aatTool($s['admin'], 'UpdateTaskTool');

    $two = aatCall($tool, ['task_id' => $s['task']->id, 'assignee' => 'Omar']);
    $none = aatCall($tool, ['task_id' => $s['task']->id, 'assignee' => 'Zainab']);

    expect($two['ambiguous'])->toBe('staff member')
        ->and($two['candidates'])->toHaveCount(2)
        ->and($none)->toContain('Nobody in this hotel matches')
        ->and($s['task']->fresh()->assigned_to_user_id)->toBeNull();

    $done = aatExpectDone(aatCall($tool, ['task_id' => $s['task']->id, 'assignee' => 'Omar Said', 'priority' => 'high']));

    expect($done['changed']['priority'])->toBe('high')
        ->and($s['task']->fresh()->assignedToUser->name)->toBe('Omar Said');
});

it('reports the same open task instead of creating it twice (R9)', function () {
    $s = aatSeed();
    $tool = aatTool($s['admin'], 'CreateTaskTool');

    aatExpectDone(aatCall($tool, ['title' => 'Fix lamp', 'room_number' => '102']));
    $again = aatCall($tool, ['title' => 'fix lamp', 'room_number' => '102']);

    expect($again['ok'])->toBeFalse()
        ->and($again['message'])->toContain('Already exists')
        ->and(Task::withoutGlobalScope('hotel')->where('title', 'ilike', 'fix lamp')->count())->toBe(1);
});

it('books an activity, refuses a second identical booking, and never books past capacity', function () {
    $s = aatSeed();
    $s['activity']->update(['daily_capacity' => 2]);
    $date = now($s['hotel']->timezone)->addDays(4)->toDateString();
    $tool = aatTool($s['admin'], 'CreateActivityBookingTool');

    aatExpectDone(aatCall($tool, ['guest' => $s['guest']->id, 'activity' => $s['activity']->name, 'scheduled_for' => $date, 'pax' => 1]));

    $again = aatCall($tool, ['guest' => $s['guest']->id, 'activity' => $s['activity']->name, 'scheduled_for' => $date, 'pax' => 1]);
    expect($again['ok'])->toBeFalse()->and($again['message'])->toContain('Already exists');

    $other = aatGuest($s['hotel']);
    $full = aatCall($tool, ['guest' => $other->id, 'activity' => $s['activity']->name, 'scheduled_for' => $date, 'pax' => 2]);

    expect($full)->toBeString()
        ->and($full)->toStartWith('Not done:')
        ->and(Booking::withoutGlobalScope('hotel')->where('guest_id', $other->id)->count())->toBe(0);
});

it('moves a booking through its lifecycle and answers a guest\'s cancellation request', function () {
    $s = aatSeed();
    $booking = $s['booking'];

    aatExpectDone(aatCall(aatTool($s['admin'], 'UpdateBookingStatusTool'), ['booking' => $booking->reference, 'status' => 'confirmed']));
    expect($booking->fresh()->status->value)->toBe('confirmed');

    expect(aatCall(aatTool($s['admin'], 'DecideBookingCancellationTool'), ['booking' => $booking->reference, 'decision' => 'approve']))
        ->toContain('no open cancellation request');

    app(BookingCancellationService::class)->request($booking->fresh(), $s['guest'], 'Plans changed');

    aatExpectDone(aatCall(aatTool($s['admin'], 'DecideBookingCancellationTool'), ['booking' => $booking->reference, 'decision' => 'approve']));
    expect($booking->fresh()->status->value)->toBe('cancelled');
});

it('saves the admin\'s own text as a hotel article, published and sent for indexing', function () {
    $s = aatSeed();

    aatExpectDone(aatCall(aatTool($s['admin'], 'CreateKnowledgeArticleTool'), [
        'title' => 'Old town shuttle',
        'content' => 'The shuttle to the old town leaves at 9:00 and 15:00 from the main gate.',
    ]));

    $article = KnowledgeBaseArticle::withoutGlobalScope('hotel')->where('title', 'Old town shuttle')->firstOrFail();

    expect($article->hotel_id)->toBe($s['hotel']->id)
        ->and($article->content)->toBe('The shuttle to the old town leaves at 9:00 and 15:00 from the main gate.')
        ->and($article->status)->toBe('published');

    Queue::assertPushed(SyncKnowledgeChunksJob::class);
});

it('cannot change a global article, and has no tool for policies, documents or global knowledge', function () {
    $s = aatSeed();
    $global = KnowledgeBaseArticle::withoutGlobalScope('hotel')->create(['hotel_id' => null, 'title' => 'Global', 'content' => 'Shared.', 'status' => 'draft']);

    expect(aatCall(aatTool($s['admin'], 'UpdateKnowledgeArticleTool'), ['article_id' => $global->id, 'title' => 'Mine now']))
        ->toContain('has no knowledge base article')
        ->and($global->fresh()->title)->toBe('Global');

    $names = collect(AdminToolset::for($s['admin']))->map->name();

    expect($names->filter(fn (string $name) => preg_match('/Polic|Document|Global/', $name))->all())->toBe([]);
});

it('asks how many people an activity booking is for (spec 046, B10)', function () {
    $s = aatSeed();
    $guest = aatGuest($s['hotel']);

    expect(aatCall(aatTool($s['admin'], 'CreateActivityBookingTool'), [
        'guest' => $guest->id, 'activity' => $s['activity']->name, 'scheduled_for' => now()->addDays(4)->toDateString(),
    ]))->toBeString()->toContain('how many people')
        ->and(Booking::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->count())->toBe(0);
});

it('takes a late start the way the desk does', function () {
    $s = aatSeed();
    $this->travelTo(now()->startOfDay()->addHours(10)->addMinutes(5));
    $hours = collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])
        ->mapWithKeys(fn (string $day) => [$day => [['start' => '10:00', 'end' => '12:00']]])->all();
    $s['activity']->update(['operating_hours' => $hours]);

    aatExpectDone(aatCall(aatTool($s['admin'], 'CreateActivityBookingTool'), [
        'guest' => aatGuest($s['hotel'])->id, 'activity' => $s['activity']->name,
        'scheduled_for' => now()->format('Y-m-d').' 10:00', 'pax' => 2,
    ]));
});

it('refuses another guest\'s reservation, and keeps linking a guest in the house (spec 046, B8)', function () {
    $s = aatSeed();
    $stranger = aatGuest($s['hotel']);
    $tool = aatTool($s['admin'], 'CreateActivityBookingTool');
    $args = ['activity' => $s['activity']->name, 'scheduled_for' => now()->addDays(4)->toDateString(), 'pax' => 1];

    expect(aatCall($tool, ['guest' => $stranger->id, 'reservation_code' => $s['code'], ...$args]))->toStartWith('Not done:')
        ->and(Booking::withoutGlobalScope('hotel')->where('guest_id', $stranger->id)->count())->toBe(0);

    $stay = fdStays($s['reservation'])[0];
    $stay->forceFill(['status' => 'in_house', 'guest_id' => $s['guest']->id])->save();
    $done = aatExpectDone(aatCall($tool, ['guest' => $s['guest']->id, ...$args]));

    expect(Booking::withoutGlobalScope('hotel')->find($done['ids']['booking_id']))
        ->stay_id->toBe($stay->id)
        ->reservation_id->toBe($s['reservation']->id);
});

it('names the activity bookings a cancellation ends, before and after (spec 046, B2)', function () {
    $s = aatSeed();
    $s['booking']->forceFill(['reservation_id' => $s['reservation']->id])->save();
    $prepaid = abBook($s['hotel'], $s['activity'], now()->addDays(3)->toDateString(), 1, [
        'guest_id' => $s['guest']->id, 'reservation_id' => $s['reservation']->id, 'charge_model' => 'prepaid',
    ]);
    $tool = new CancelReservationTool($s['hotel']);
    $request = new Request(['code' => $s['code']]);

    expect($tool->confirmationSummary($request, 'en'))
        ->toContain('will be cancelled', $s['booking']->reference, 'prepaid', $prepaid->reference)
        ->and($tool->confirmationSummary($request, 'ar'))
        ->toContain('سيتم إلغاء', $s['booking']->reference, 'مدفوعة مسبقًا', $prepaid->reference);

    $done = json_decode((string) $tool->handle($request), true);

    expect($done['changed']['activity_bookings'])
        ->toHaveKey('cancelled.0.reference', $s['booking']->reference)
        ->toHaveKey('kept_prepaid.0.reference', $prepaid->reference);
});

it('lists bookings left outside new reservation dates', function () {
    $s = aatSeed();
    $s['booking']->forceFill(['reservation_id' => $s['reservation']->id])->save();

    $done = aatExpectDone(aatCall(aatTool($s['admin'], 'UpdateReservationTool'), [
        'code' => $s['code'],
        'departure_date' => $s['reservation']->arrival_date->copy()->addDay()->toDateString(),
    ]));

    expect($done['changed']['activity_bookings']['needs_attention'][0]['reference'])->toBe($s['booking']->reference)
        ->and($s['booking']->fresh()->status->value)->toBe('pending');
});

it('passes a note to the guest when the admin cancels, and shows it before they confirm (spec 048)', function (string $tool, array $args) {
    $s = aatSeed();
    $booking = $s['booking'];

    if ($tool === 'DecideBookingCancellationTool') {
        app(BookingCancellationService::class)->request($booking, $booking->guest, 'Ill');
    }

    $args = ['booking' => $booking->reference, 'guest_note' => 'We hope to see you again.', ...$args];

    foreach (['en', 'ar'] as $locale) {
        expect(aatTool($s['admin'], $tool)->inner()->confirmationSummary(new Request($args), $locale))->toContain('We hope to see you again.');
    }

    aatExpectDone(aatCall(aatTool($s['admin'], $tool), $args));

    expect($booking->fresh()->guestUpdate->guest_note)->toBe('We hope to see you again.');
})->with([
    'cancelling' => ['UpdateBookingStatusTool', ['status' => 'cancelled', 'reason' => 'Boat broken']],
    'approving a request' => ['DecideBookingCancellationTool', ['decision' => 'approve']],
]);
