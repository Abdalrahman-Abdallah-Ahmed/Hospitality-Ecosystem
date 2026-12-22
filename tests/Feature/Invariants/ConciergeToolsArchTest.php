<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Tools\CheckInTool;
use App\Ai\Tools\CheckOutTool;
use App\Ai\Tools\CreateBookingTool;
use App\Ai\Tools\CreateGuestServiceRequestTool;
use App\Ai\Tools\EscalateToHumanTool;
use App\Ai\Tools\GetActivitiesTool;
use App\Ai\Tools\GetGuestAvailabilityTool;
use App\Ai\Tools\GetOwnBookingsTool;
use App\Ai\Tools\GetOwnRequestsTool;
use App\Ai\Tools\GetOwnReservationTool;
use App\Ai\Tools\GetRecommendationsTool;
use App\Ai\Tools\GetTaskCategoriesTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Ai\Tools\NoShowTool;
use App\Ai\Tools\RequestBookingCancellationTool;
use App\Ai\Tools\RequestRoomChangeTool;
use App\Ai\Tools\SaveGuestEmailTool;
use App\Ai\Tools\SetContactPreferenceTool;
use App\Ai\Tools\UpdateRecommendationTool;
use App\Http\Controllers\Reservations\ReservationController;
use App\Http\Controllers\Reservations\StayController;
use App\Services\BookingService;
use App\Services\MaintenanceService;
use App\Services\NoShowService;
use App\Services\StayLifecycleService;
use App\Support\Reservations\RoomAssignmentRules;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The guest limits are enforced by what the Concierge can call, not by its
| prompt (SPEC-007 FR-031, SC-004). This pins the guest tool set and keeps
| room, stay and booking-status code out of reach of every guest tool.
|
| When a story adds a guest tool, it adds it to GUEST_TOOLS in the same
| commit; the final set must match contracts/concierge-tools.md.
*/

uses(RefreshDatabase::class);

const GUEST_TOOLS = [
    GetOwnReservationTool::class,
    GetOwnBookingsTool::class,
    GetOwnRequestsTool::class,
    GetActivitiesTool::class,
    GetGuestAvailabilityTool::class,
    KnowledgeSearchTool::class,
    GetRecommendationsTool::class,
    GetTaskCategoriesTool::class,
    UpdateRecommendationTool::class,
    CreateBookingTool::class,
    RequestBookingCancellationTool::class,
    CreateGuestServiceRequestTool::class,
    RequestRoomChangeTool::class,
    EscalateToHumanTool::class,
    SetContactPreferenceTool::class,
    SaveGuestEmailTool::class,
];

it('gives the Concierge exactly the guest tool set', function () {
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel);
    $reservation = gsInHouse($hotel, $guest);
    $agent = new GuestConciergeAgent($guest, $hotel, $reservation);
    $guestTools = collect(GUEST_TOOLS)->sort()->values()->all();

    // Every tool it can be given, whatever the turn's facts (spec 041, FR-016).
    expect(collect(toolClasses($agent->allTools()))->sort()->values()->all())->toBe($guestTools);

    // A guest whose facts unlock every tool gets exactly that set: a booking
    // to cancel, a recommendation they were offered and no email address yet.
    $guest->update(['email' => null]);
    $activity = rapActivity($hotel, 'Snorkeling');
    abBook($hotel, $activity, now($hotel->timezone)->addDay()->toDateString(), 1, ['guest_id' => $guest->id, 'reservation_id' => $reservation->id]);
    rapRecommendation($reservation, $activity, 'sent', ['delivered_at' => now()]);
    $unlocked = new GuestConciergeAgent($guest, $hotel, $reservation);

    expect(collect(toolClasses($unlocked->tools()))->sort()->values()->all())->toBe($guestTools);
});

it('never gives a turn a guest tool outside the guest tool set', function () {
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel);

    foreach ([null, gsInHouse($hotel, $guest)] as $reservation) {
        $agent = new GuestConciergeAgent($guest, $hotel, $reservation);

        expect(array_diff(toolClasses($agent->tools()), GUEST_TOOLS))->toBe([]);
    }
});

arch('guest tools never reach check-in, check-out, no-shows or room assignment')
    ->expect(GUEST_TOOLS)
    ->not->toUse([
        StayLifecycleService::class,
        StayController::class,
        ReservationController::class,
        CheckInTool::class,
        CheckOutTool::class,
        NoShowTool::class,
        NoShowService::class,
        RoomAssignmentRules::class,
        MaintenanceService::class,
    ]);

arch('the cancellation-request tool only asks, it never touches the booking service')
    ->expect(RequestBookingCancellationTool::class)
    ->not->toUse(BookingService::class);

it('has no guest tool that changes a booking status', function () {
    foreach (GUEST_TOOLS as $tool) {
        $source = file_get_contents((new ReflectionClass($tool))->getFileName());

        expect($source)->not->toMatch('/->(cancel|updateStatus|realise|confirm|markNoShow)\(/', "{$tool} changes a booking status");
    }
});
