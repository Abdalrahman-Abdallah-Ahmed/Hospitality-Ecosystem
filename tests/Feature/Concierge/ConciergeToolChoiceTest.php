<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Tools\CreateBookingTool;
use App\Ai\Tools\CreateGuestServiceRequestTool;
use App\Ai\Tools\EscalateToHumanTool;
use App\Ai\Tools\GetRecommendationsTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Ai\Tools\RequestBookingCancellationTool;
use App\Ai\Tools\RequestRoomChangeTool;
use App\Ai\Tools\UpdateRecommendationTool;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
 * Spec 041, FR-016: the Concierge's tools are chosen by code from the guest's
 * facts. A tool is left out only when it could only refuse or has nothing to
 * act on; every other tool is always there, and the set never leaves the
 * Concierge's own tools.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
});

/**
 * @return list<class-string>
 */
function ctcOffered(Guest $guest, Hotel $hotel, ?Reservation $reservation): array
{
    $agent = new GuestConciergeAgent($guest, $hotel, $reservation);
    $offered = toolClasses($agent->tools());

    // The instructions read the same list the model is given.
    expect($agent->turnState()->offeredTools)->toBe(array_map('class_basename', $offered))
        ->and(array_diff($offered, toolClasses($agent->allTools())))->toBe([]);

    return $offered;
}

it('leaves out the request and booking tools for a guest with no reservation, and keeps escalation', function () {
    $hotel = rapHotel();
    $guest = gsGuest($hotel);

    expect(ctcOffered($guest, $hotel, null))
        ->not->toContain(CreateBookingTool::class, CreateGuestServiceRequestTool::class, RequestRoomChangeTool::class)
        ->toContain(EscalateToHumanTool::class, KnowledgeSearchTool::class);
});

it('keeps booking but leaves out requests when the only reservation is over', function () {
    $hotel = rapHotel();
    $guest = gsGuest($hotel);

    expect(ctcOffered($guest, $hotel, gsPast($hotel, $guest)))
        ->toContain(CreateBookingTool::class)
        ->not->toContain(CreateGuestServiceRequestTool::class, RequestRoomChangeTool::class);
});

it('offers the request tools when another of the guest\'s reservations is still live', function () {
    $hotel = rapHotel();
    $guest = gsGuest($hotel);
    gsUpcoming($hotel, $guest);

    expect(ctcOffered($guest, $hotel, gsPast($hotel, $guest)))
        ->toContain(CreateGuestServiceRequestTool::class, RequestRoomChangeTool::class);
});

it('keeps the cancellation request even with no open booking, so the tool can say there is none', function () {
    $hotel = rapHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);

    expect(ctcOffered($guest, $hotel, $reservation))->toContain(RequestBookingCancellationTool::class);
});

it('offers the recommendation tools only once the guest was offered a recommendation', function () {
    $hotel = rapHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    $recommendation = rapRecommendation($reservation, rapActivity($hotel), 'approved');

    // Approved but never offered: there is nothing to react to.
    expect(ctcOffered($guest, $hotel, $reservation))->not->toContain(GetRecommendationsTool::class, UpdateRecommendationTool::class);

    $recommendation->forceFill(['status' => 'sent', 'delivered_at' => now()])->saveQuietly();

    expect(ctcOffered($guest, $hotel, $reservation))->toContain(GetRecommendationsTool::class, UpdateRecommendationTool::class);
});

it('offers the recommendation tools on a turn that may pitch', function () {
    rapPitchingOn();
    $hotel = rapHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, rapActivity($hotel), 'approved');
    $agent = new GuestConciergeAgent($guest, $hotel, $reservation, rapTurn($guest, $reservation));

    expect(toolClasses($agent->tools()))->toContain(UpdateRecommendationTool::class);
});
