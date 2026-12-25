<?php

use App\Enums\ActorKind;
use App\Enums\CreatedBy;
use App\Enums\EvidenceLevel;
use App\Enums\ReservationStatus;
use App\Enums\UserRole;
use App\Models\AiInsights;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Stay;
use App\Models\Task;
use App\Models\User;
use App\Services\StayService;
use App\Support\Audit\EventLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function elApiHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function elAdminWithHotel(): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Event Log Hotel',
        'slug' => 'event-log-hotel-'.uniqid(),
        'currency' => 'USD',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function elGuest(Hotel $hotel): Guest
{
    return Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.uniqid(), 'channel' => 'booking_com']);
}

function elReservation(Hotel $hotel, Guest $guest): Reservation
{
    return Reservation::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'reservation_id' => 'RES-'.Str::random(8),
        'arrival_date' => '2026-09-01',
        'departure_date' => '2026-09-04',
        'status' => ReservationStatus::CONFIRMED->value,
        'reservation_value' => 100,
    ]);
}

function lastEvent(string $eventType): ?EventLog
{
    return EventLog::withoutGlobalScope('hotel')
        ->where('event_type', $eventType)
        ->orderByDesc('occurred_at')
        ->first();
}

it('logs who changed a reservation value and the old value', function () {
    [$admin, $hotel] = elAdminWithHotel();
    $reservation = elReservation($hotel, elGuest($hotel));

    $this->actingAs($admin);
    $reservation->update(['reservation_value' => 250]);

    $event = lastEvent('reservation.updated');

    expect($event)->not->toBeNull()
        ->and($event->actor_id)->toBe($admin->id)
        ->and($event->actor_kind)->toBe(ActorKind::USER)
        ->and((float) $event->changes['reservation_value']['from'])->toBe(100.0)
        ->and((float) $event->changes['reservation_value']['to'])->toBe(250.0);
});

it('only records allow-listed attributes in changes', function () {
    [, $hotel] = elAdminWithHotel();
    $guest = Guest::create(['hotel_id' => $hotel->id, 'phone_number' => '+20 100 000 0000']);

    // Changing the phone number recomputes identity_hash in the model's own
    // saving hook — that derived field must not leak into the audit trail.
    $guest->update(['phone_number' => '+20 111 111 1111', 'first_name' => 'Sara']);

    $event = lastEvent('guest.updated');

    expect($event->changes)->toHaveKeys(['phone_number', 'first_name'])
        ->and($event->changes)->not->toHaveKey('identity_hash');
});

it('logs who flagged a guest as VIP', function () {
    [$admin, $hotel] = elAdminWithHotel();
    $guest = elGuest($hotel);

    $this->actingAs($admin);
    $guest->update(['is_vip' => true]);

    $event = lastEvent('guest.updated');

    expect($event->actor_id)->toBe($admin->id)
        ->and((bool) $event->changes['is_vip']['from'])->toBeFalse()
        ->and((bool) $event->changes['is_vip']['to'])->toBeTrue();
});

it('records actor_kind = ai_agent for an AI-created insight', function () {
    [, $hotel] = elAdminWithHotel();

    EventLogger::asAiAgent(fn () => AiInsights::create([
        'hotel_id' => $hotel->id,
        'title' => 'Occupancy dipping midweek',
        'description' => 'Consider a midweek package.',
        'category' => 'general',
        'insight_type' => 'general',
    ]));

    $event = lastEvent('ai_insights.created');

    expect($event->actor_kind)->toBe(ActorKind::AI_AGENT)
        ->and($event->actor_id)->toBeNull();
});

it('defaults a new AI insight to evidence level L3', function () {
    [, $hotel] = elAdminWithHotel();

    $insight = AiInsights::create([
        'hotel_id' => $hotel->id,
        'title' => 'x',
        'description' => 'y',
        'category' => 'general',
        'insight_type' => 'general',
    ]);

    expect($insight->fresh()->evidence_level)->toBe(EvidenceLevel::L3);
});

it('keeps the event after its subject is soft-deleted', function () {
    [, $hotel] = elAdminWithHotel();
    $reservation = elReservation($hotel, elGuest($hotel));
    $id = $reservation->id;

    $reservation->delete();

    expect(EventLog::withoutGlobalScope('hotel')->where('subject_id', $id)->where('event_type', 'reservation.created')->exists())->toBeTrue()
        ->and(EventLog::withoutGlobalScope('hotel')->where('subject_id', $id)->where('event_type', 'reservation.deleted')->exists())->toBeTrue();
});

it('blocks updates and deletes on an event log row', function () {
    [, $hotel] = elAdminWithHotel();
    elGuest($hotel);
    $event = lastEvent('guest.created');

    expect(fn () => $event->update(['reason' => 'tampered']))->toThrow(RuntimeException::class);
    expect(fn () => $event->delete())->toThrow(RuntimeException::class);
});

it('names stay lifecycle events by status', function () {
    [, $hotel] = elAdminWithHotel();
    $stay = Stay::create([
        'hotel_id' => $hotel->id,
        'guest_id' => elGuest($hotel)->id,
        'planned_arrival_date' => '2026-09-01',
        'planned_departure_date' => '2026-09-04',
    ]);

    $service = app(StayService::class);
    $service->checkIn($stay, now());
    expect(lastEvent('stay.checked_in'))->not->toBeNull();

    $service->checkOut($stay, now());
    expect(lastEvent('stay.checked_out'))->not->toBeNull();
});

it('returns a record history scoped to the caller hotel', function () {
    [$admin, $hotel] = elAdminWithHotel();
    [$otherAdmin] = elAdminWithHotel();

    $reservation = elReservation($hotel, elGuest($hotel));
    $this->actingAs($admin);
    $reservation->update(['reservation_value' => 500]);

    $this->withHeaders(elApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson("/api/history/reservation/{$reservation->id}")
        ->assertOk()
        ->assertJsonPath('body.meta.total', 2); // created + updated

    $this->withHeaders(elApiHeaders())->actingAs($otherAdmin, 'sanctum')
        ->getJson("/api/history/reservation/{$reservation->id}")
        ->assertNotFound();
});

it('rejects an unknown history type', function () {
    [$admin] = elAdminWithHotel();

    $this->withHeaders(elApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/history/widgets/some-id')
        ->assertNotFound();
});

it('keeps the names of who and what after both are deleted', function () {
    [$admin, $hotel] = elAdminWithHotel();
    $this->actingAs($admin);
    $guest = elGuest($hotel);
    $guest->update(['first_name' => 'Mona', 'last_name' => 'Adel']);
    $guest->delete();
    $name = $admin->name;
    $admin->delete();

    $event = lastEvent('guest.deleted');

    expect($event->subject_name)->toBe('Mona Adel')
        ->and($event->actor_name)->toBe($name)
        ->and($event->result->value)->toBe('succeeded')
        ->and($event->ai_category)->toBeNull()
        ->and($event->ai_agent)->toBeNull()
        ->and($event->ai_run_id)->toBeNull();
});

it('stamps an AI write with its agent, tool and conversation', function () {
    [$admin, $hotel] = elAdminWithHotel();

    EventLogger::asAiAgent(fn () => elGuest($hotel), onBehalfOf: $admin, ai: [
        'agent' => 'admin_advisor', 'tool' => 'CreateGuestTool', 'conversation_id' => 'conv-1',
    ]);

    $event = lastEvent('guest.created');

    expect($event->ai_category->value)->toBe('data_change')
        ->and($event->ai_agent->value)->toBe('admin_advisor')
        ->and($event->ai_tool)->toBe('CreateGuestTool')
        ->and($event->conversation_id)->toBe('conv-1')
        ->and($event->actor_name)->toBe($admin->name);
});

it('never takes a name from text the AI wrote, even when staff edit the task', function () {
    [$admin, $hotel] = elAdminWithHotel();
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Guest says the sink leaks', 'status' => 'pending', 'created_by' => CreatedBy::AI]);
    $this->actingAs($admin);
    $task->update(['title' => 'Fix sink']);

    $event = lastEvent('task.updated');

    expect($event->subject_name)->toBeNull()
        ->and($event->context['hidden_fields'])->toBe(['title', 'description', 'guest_signal']);
});
