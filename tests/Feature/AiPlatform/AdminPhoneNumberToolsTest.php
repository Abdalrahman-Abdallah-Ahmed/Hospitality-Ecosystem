<?php

use App\Ai\Tools\CreateGuestTool;
use App\Ai\Tools\CreateReservationTool;
use App\Ai\Tools\UpdateGuestTool;
use App\Ai\Tools\UpdateReservationTool;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Support\Audit\EventLogger;
use App\Support\Reservations\ReservationCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;

/*
| Spec 047, contracts/ai-tools.md: the Admin AI saves and finds phone numbers
| in full, and refuses what cannot be completed, saving nothing.
*/

uses(RefreshDatabase::class);

function pntHotel(?string $country = 'EG'): Hotel
{
    $hotel = avHotel();
    $hotel->update(['country_code' => $country]);

    // The hotel's own single-property account was created with its country.
    if ($country === null) {
        $hotel->hotelGroup()->update(['country_code' => null]);
    }

    return $hotel->fresh();
}

function pntCall(object $tool, array $arguments): string
{
    return (string) EventLogger::asAiAgent(fn () => $tool->handle(new Request($arguments)));
}

function pntReservation(Hotel $hotel): Reservation
{
    $type = avType($hotel, 'Deluxe');
    avRooms($hotel, $type, 3);

    return ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => gsGuest($hotel, ['phone_number' => '+201001230001'])->id,
        'reservation_id' => 'PNT-1',
        'arrival_date' => now()->addDays(7)->toDateString(),
        'departure_date' => now()->addDays(9)->toDateString(),
        'status' => 'confirmed',
        'adults' => 2,
        'children' => 0,
        'children_ages' => [],
        'reservation_value' => 100,
    ], [['room_type_id' => $type->id]]);
}

it('saves a guest created with a local number in full and shows the saved number', function () {
    $hotel = pntHotel();

    $result = pntCall(new CreateGuestTool($hotel), ['phone_number' => '01121212122', 'first_name' => 'Hany']);

    expect(Guest::where('hotel_id', $hotel->id)->sole()->phone_number)->toBe('+201121212122')
        ->and($result)->toContain('+201121212122');
});

it('returns the existing guest when the same number is typed another way', function () {
    $hotel = pntHotel();
    pntCall(new CreateGuestTool($hotel), ['phone_number' => '+201121212122', 'first_name' => 'Hany']);

    $again = pntCall(new CreateGuestTool($hotel), ['phone_number' => '01121212122', 'first_name' => 'Hany']);

    expect($again)->toContain('already exists')
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(1);
});

it('refuses a number it cannot complete when creating a guest, saving nothing', function () {
    $hotel = pntHotel();

    $result = pntCall(new CreateGuestTool($hotel), ['phone_number' => '0112121', 'first_name' => 'Hany']);

    expect($result)->toStartWith('Not done:')
        ->and($result)->toContain(__('phone.phone_unrecognized', [], 'en'))
        ->and($result)->toContain('Nothing was changed')
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('asks for the country code when the hotel has none', function () {
    $hotel = pntHotel(null);

    $result = pntCall(new CreateGuestTool($hotel), ['phone_number' => '01121212122']);

    expect($result)->toContain(__('phone.phone_country_unknown', [], 'en'))
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('completes a number when updating a guest, and refuses a bad one leaving the guest as it was', function () {
    $hotel = pntHotel();
    $guest = gsGuest($hotel, ['phone_number' => '+201001230001']);

    $done = pntCall(new UpdateGuestTool($hotel), ['guest_id' => $guest->id, 'phone_number' => '01121212122']);

    expect($done)->toContain('+201121212122')
        ->and($guest->fresh()->phone_number)->toBe('+201121212122');

    $refused = pntCall(new UpdateGuestTool($hotel), ['guest_id' => $guest->id, 'phone_number' => '0112121']);

    expect($refused)->toStartWith('Not done:')
        ->and($guest->fresh()->phone_number)->toBe('+201121212122');
});

it('finds a guest by a local or a full number', function () {
    $hotel = pntHotel();
    $guest = gsGuest($hotel, ['phone_number' => '+201121212122']);

    foreach (['01121212122', '+20 112 121 2122', '201121212122'] as $typed) {
        $found = pntCall(new UpdateGuestTool($hotel), ['guest_id' => $typed, 'is_vip' => true]);

        expect($found)->toContain($guest->id);
    }
});

it('creates a reservation for a guest typed with a local number', function () {
    $hotel = pntHotel();
    $type = avType($hotel, 'Deluxe');
    avRooms($hotel, $type, 3);

    $result = pntCall(new CreateReservationTool($hotel), [
        'guest_phone' => '01121212122',
        'guest_first_name' => 'Hany',
        'rooms' => [['room_type' => 'Deluxe']],
        'arrival_date' => now()->addDays(10)->toDateString(),
        'departure_date' => now()->addDays(12)->toDateString(),
    ]);

    expect($result)->not->toContain('Not done')
        ->and(Guest::where('hotel_id', $hotel->id)->where('first_name', 'Hany')->sole()->phone_number)->toBe('+201121212122');
});

it('refuses a reservation whose guest phone cannot be completed, creating nothing', function () {
    $hotel = pntHotel();
    $type = avType($hotel, 'Deluxe');
    avRooms($hotel, $type, 3);

    $result = pntCall(new CreateReservationTool($hotel), [
        'guest_phone' => '0112121',
        'rooms' => [['room_type' => 'Deluxe']],
        'arrival_date' => now()->addDays(10)->toDateString(),
        'departure_date' => now()->addDays(12)->toDateString(),
    ]);

    expect($result)->toStartWith('Not done:')->toContain(__('phone.phone_unrecognized', [], 'en'))->toContain('Nothing was created')
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(0)
        ->and(Reservation::where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('still refuses a placeholder instead of a phone', function () {
    $hotel = pntHotel();

    expect(pntCall(new CreateReservationTool($hotel), ['guest_phone' => 'unknown']))
        ->toStartWith("Not done: guest_phone must be the guest's real phone number");
});

it('refuses a bad phone in a reservation guest list, changing nothing', function () {
    $hotel = pntHotel();
    $reservation = pntReservation($hotel);

    $result = pntCall(new UpdateReservationTool($hotel), [
        'code' => 'PNT-1',
        'guests' => [
            ['guest_id' => $reservation->guest_id, 'is_primary' => true],
            ['phone_number' => '0112121', 'first_name' => 'Mona', 'is_primary' => false],
        ],
    ]);

    expect($result)->toStartWith('Not done:')
        ->and($reservation->reservationGuests()->count())->toBe(1)
        ->and(Guest::where('hotel_id', $hotel->id)->count())->toBe(1);
});
