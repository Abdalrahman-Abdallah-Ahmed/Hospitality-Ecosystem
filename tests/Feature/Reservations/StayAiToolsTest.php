<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Tools\CheckInTool;
use App\Ai\Tools\CheckOutTool;
use App\Ai\Tools\GetStaysTool;
use App\Enums\ActorKind;
use App\Enums\Permission;
use App\Enums\StayStatus;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
| The Admin AI checks guests in and out through the same service, rules and
| permissions as the front desk (spec User Story 5, FR-023–FR-025).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function aiCall(object $tool, array $input): string
{
    return (string) $tool->handle(new ToolRequest($input));
}

it('checks a reservation in, audited as the AI acting for the admin', function () {
    [$hotel, $type, [$a, $b]] = fdHotel();
    $reservation = fdBook($hotel, $type, [$a->id, $b->id]);
    $this->actingAs(adminOfHotel($hotel));

    $answer = aiCall(new CheckInTool($hotel, adminOfHotel($hotel)), ['reservation_id' => $reservation->reservation_id]);

    expect($answer)->toContain('Checked in')->toContain('checked_in')
        ->and(collect(fdStays($reservation))->pluck('status')->unique()->all())->toBe([StayStatus::IN_HOUSE]);

    $audit = EventLog::where('event_type', 'stay.checked_in')->get();
    expect($audit)->toHaveCount(2)
        ->and($audit->pluck('actor_kind')->map(fn ($kind) => $kind->value ?? $kind)->unique()->all())->toBe([ActorKind::AI_AGENT->value])
        ->and($audit->pluck('actor_id')->unique()->all())->toBe([adminOfHotel($hotel)->id]);
});

it('assigns a named room to an unassigned line at check-in', function () {
    [$hotel, $type, [$a]] = fdHotel();
    $reservation = fdBook($hotel, $type, [null]);

    aiCall(new CheckInTool($hotel, adminOfHotel($hotel)), [
        'reservation_id' => $reservation->reservation_id,
        'assign' => [['room_type' => 'Deluxe', 'room_number' => $a->room_number]],
    ]);

    expect(fdStays($reservation)[0]->fresh()->room_id)->toBe($a->id)
        ->and(fdStays($reservation)[0]->fresh()->status)->toBe(StayStatus::IN_HOUSE);
});

it('reports the same reason the front desk gets, and changes nothing', function () {
    [$hotel, $type] = fdHotel();
    $reservation = fdBook($hotel, $type, [null]);

    $answer = aiCall(new CheckInTool($hotel, adminOfHotel($hotel)), ['reservation_id' => $reservation->reservation_id]);

    expect($answer)->toBe('Not done: Assign or name a room first.')
        ->and(fdStays($reservation)[0]->fresh()->status)->toBe(StayStatus::EXPECTED);
});

it('refuses for a user without the permission', function () {
    [$hotel, $type, [$a]] = fdHotel();
    $reservation = fdBook($hotel, $type, [$a->id]);
    $employee = fdEmployee($hotel, [Permission::STAYS_VIEW]);

    expect(aiCall(new CheckInTool($hotel, $employee), ['reservation_id' => $reservation->reservation_id]))
        ->toBe('You do not have permission to check guests in.')
        ->and(aiCall(new CheckOutTool($hotel, $employee), ['reservation_id' => $reservation->reservation_id]))
        ->toBe('You do not have permission to check guests out.')
        ->and(aiCall(new GetStaysTool($hotel, fdEmployee($hotel, [])), ['list' => 'arrivals']))
        ->toBe('You do not have permission to view stays.')
        ->and(fdStays($reservation)[0]->fresh()->status)->toBe(StayStatus::EXPECTED);
});

it('checks only the named rooms out, with a cleaning task each', function () {
    [$hotel, $type, [$a, $b]] = fdHotel();
    $reservation = fdBook($hotel, $type, [$a->id, $b->id]);
    aiCall(new CheckInTool($hotel, adminOfHotel($hotel)), ['reservation_id' => $reservation->reservation_id]);

    $answer = aiCall(new CheckOutTool($hotel, adminOfHotel($hotel)), ['reservation_id' => $reservation->reservation_id, 'room_numbers' => [$a->room_number]]);

    [$first, $second] = fdStays($reservation);
    expect($answer)->toContain('Checked out')
        ->and($first->fresh()->status)->toBe(StayStatus::DEPARTED)
        ->and($second->fresh()->status)->toBe(StayStatus::IN_HOUSE)
        ->and(Task::withoutGlobalScope('hotel')->count())->toBe(1);
});

it('lists arrivals the same way the endpoint does', function () {
    [$hotel, $type, [$a]] = fdHotel();
    $reservation = fdBook($hotel, $type, [$a->id, null]);

    $result = json_decode(aiCall(new GetStaysTool($hotel, adminOfHotel($hotel)), ['list' => 'arrivals']), true);
    $endpoint = fdGet($this, adminOfHotel($hotel), '/api/stays/arrivals')->json('body.stays');

    expect($result['stays'])->toHaveCount(count($endpoint))
        ->and(collect($result['stays'])->pluck('reservation')->unique()->all())->toBe([$reservation->reservation_id])
        ->and(collect($result['stays'])->pluck('room_number')->sort()->values()->all())->toBe(collect([$a->room_number, 'unassigned'])->sort()->values()->all());
});

it('never finds another hotel\'s reservation', function () {
    [$hotel, $type, [$a]] = fdHotel();
    [$other] = fdHotel();
    $reservation = fdBook($hotel, $type, [$a->id]);

    expect(aiCall(new CheckInTool($other, adminOfHotel($other)), ['reservation_id' => $reservation->reservation_id]))
        ->toBe('This hotel has no reservation with that code.');
});

it('gives the Admin AI the three tools and the Concierge none, telling guests to ask the front desk', function () {
    [$hotel] = fdHotel();
    $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-ai', 'channel' => 'booking_com']);

    $adminTools = collect((new AdminAdvisorAgent(adminOfHotel($hotel)))->tools())->map(fn ($tool) => $tool->inner()::class);
    expect($adminTools)->toContain(CheckInTool::class, CheckOutTool::class, GetStaysTool::class);

    $concierge = new GuestConciergeAgent($guest, $hotel);
    $conciergeTools = collect($concierge->tools())->map(fn ($tool) => $tool::class);
    expect($conciergeTools)->not->toContain(CheckInTool::class)->not->toContain(CheckOutTool::class)
        ->and((string) $concierge->instructions())->toContain('front desk');
});

it('names the activity bookings an early check-out ends, for several rooms at once (spec 046)', function () {
    [$hotel, $reservation, $activity] = rbSetup(3);
    $admin = adminOfHotel($hotel);
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk();
    $booking = rbBook($reservation, $activity, 1);
    $numbers = array_map(fn ($stay) => $stay->fresh()->room->room_number, fdStays($reservation));
    $tool = new CheckOutTool($hotel, $admin);
    $some = ['reservation_id' => $reservation->reservation_id, 'room_numbers' => [$numbers[0]]];
    $rest = ['reservation_id' => $reservation->reservation_id, 'room_numbers' => $numbers];

    expect($tool->confirmationSummary(new ToolRequest($some), 'en'))->not->toContain($booking->reference)
        ->and(aiCall($tool, $some))->not->toContain($booking->reference)
        ->and($tool->confirmationSummary(new ToolRequest($rest), 'en'))->toContain('will be cancelled', $booking->reference)
        ->and($tool->confirmationSummary(new ToolRequest($rest), 'ar'))->toContain('سيتم إلغاء', $booking->reference)
        ->and(aiCall($tool, $rest))->toContain('Activity bookings cancelled', $booking->reference)
        ->and($booking->fresh()->status->value)->toBe('cancelled');
});
