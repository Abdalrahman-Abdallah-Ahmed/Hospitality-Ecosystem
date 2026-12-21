<?php

use App\Ai\Tools\CreateBookingTool;
use App\Enums\ChargeModel;
use App\Models\Booking;
use App\Models\Guest;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;

/*
| A booking's value follows the price basis, the party and the activity
| (spec 046, User Story 4; data-model.md "Value rule").
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    $this->travelTo('2026-10-05 09:00:00');
});

function bvDesk($test, $hotel, $activity, array $payload = [])
{
    return fdPost($test, adminOfHotel($hotel), '/api/booking', [
        'guest_id' => abGuest($hotel)->id, 'activity_id' => $activity?->id, 'scheduled_date' => '2026-10-07',
        'pax' => 3, 'charge_model' => 'pay_on_site', ...$payload,
    ]);
}

function bvEdit($test, $hotel, string $id, array $payload)
{
    return abPatch($test, adminOfHotel($hotel), "/api/booking/{$id}", $payload);
}

function bvTour($hotel, array $attributes = [])
{
    return abActivity($hotel, ['name' => 'Tour '.uniqid(), 'price' => 40, ...$attributes]);
}

it('multiplies a per-person price by the party, and not a per-booking one', function () {
    $hotel = avHotel();

    bvDesk($this, $hotel, bvTour($hotel))->assertCreated()
        ->assertJsonPath('body.expected_value', '120.00')
        ->assertJsonPath('body.unit_price', '40.00')
        ->assertJsonPath('body.price_basis', 'per_person')
        ->assertJsonPath('body.value_entered', false);
    bvDesk($this, $hotel, bvTour($hotel, ['price' => 90, 'price_basis' => 'per_booking']))->assertCreated()
        ->assertJsonPath('body.expected_value', '90.00');
    bvDesk($this, $hotel, bvTour($hotel, ['price' => 0]))->assertCreated()->assertJsonPath('body.expected_value', '0.00');
});

it('gives an included activity its full value', function () {
    $hotel = avHotel();

    bvDesk($this, $hotel, bvTour($hotel), ['charge_model' => 'included'])->assertCreated()
        ->assertJsonPath('body.expected_value', '120.00')
        ->assertJsonPath('body.charge_model', 'included');
});

it('follows the party at the price the booking was made with', function () {
    $hotel = avHotel();
    $tour = bvTour($hotel);
    $id = bvDesk($this, $hotel, $tour)->json('body.id');
    $tour->update(['price' => 55, 'price_basis' => 'per_booking']);

    expect(Booking::withoutGlobalScope('hotel')->find($id)->expected_value)->toBe('120.00');
    bvEdit($this, $hotel, $id, ['pax' => 2])->assertOk()->assertJsonPath('body.expected_value', '80.00');
    bvEdit($this, $hotel, $id, ['notes' => 'Vegetarian'])->assertOk()->assertJsonPath('body.expected_value', '80.00');
});

it('takes the price, basis and currency of a new activity', function () {
    $hotel = avHotel();
    $id = bvDesk($this, $hotel, bvTour($hotel), ['expected_value' => 100])->json('body.id');
    $cruise = bvTour($hotel, ['price' => 90, 'price_basis' => 'per_booking', 'currency' => 'EUR']);

    bvEdit($this, $hotel, $id, ['activity_id' => $cruise->id])->assertOk()
        ->assertJsonPath('body.expected_value', '90.00')
        ->assertJsonPath('body.unit_price', '90.00')
        ->assertJsonPath('body.price_basis', 'per_booking')
        ->assertJsonPath('body.currency', 'EUR')
        ->assertJsonPath('body.value_entered', false);
});

it('keeps a value staff entered until they change it', function () {
    $hotel = avHotel();
    $id = bvDesk($this, $hotel, bvTour($hotel), ['expected_value' => 100])->assertCreated()
        ->assertJsonPath('body.expected_value', '100.00')
        ->assertJsonPath('body.value_entered', true)
        ->json('body.id');

    bvEdit($this, $hotel, $id, ['pax' => 5])->assertOk()->assertJsonPath('body.expected_value', '100.00');
    bvEdit($this, $hotel, $id, ['expected_value' => 75.5])->assertOk()->assertJsonPath('body.expected_value', '75.50');
    bvEdit($this, $hotel, $id, ['expected_value' => null])->assertOk()
        ->assertJsonPath('body.expected_value', '200.00')
        ->assertJsonPath('body.value_entered', false);
    bvEdit($this, $hotel, $id, ['activity_id' => bvTour($hotel)->id, 'expected_value' => 60])->assertOk()
        ->assertJsonPath('body.expected_value', '60.00')
        ->assertJsonPath('body.value_entered', true);
    bvEdit($this, $hotel, $id, ['expected_value' => -1])->assertStatus(422);
});

it('has no price for free text, and keeps the amount when a booking becomes one', function () {
    $hotel = avHotel();
    bvDesk($this, $hotel, null, ['item_name' => 'Private dinner'])->assertCreated()
        ->assertJsonPath('body.expected_value', null)->assertJsonPath('body.unit_price', null);

    $id = bvDesk($this, $hotel, bvTour($hotel))->json('body.id');
    bvEdit($this, $hotel, $id, ['activity_id' => null])->assertOk()
        ->assertJsonPath('body.expected_value', '120.00')
        ->assertJsonPath('body.unit_price', null)
        ->assertJsonPath('body.value_entered', true);
});

it('refuses a value too large to record', function () {
    $hotel = avHotel();

    bvDesk($this, $hotel, bvTour($hotel, ['price' => 9999999999]), ['pax' => 2])->assertStatus(422);
    bvDesk($this, $hotel, bvTour($hotel), ['expected_value' => 99999999999])->assertStatus(422);
});

it('prices an older booking at its activity\'s price when it is first recalculated', function () {
    $hotel = avHotel();
    $booking = abBook($hotel, bvTour($hotel), '2026-10-07', 1);
    $booking->forceFill(['unit_price' => null, 'price_basis' => null])->save();

    bvEdit($this, $hotel, $booking->id, ['pax' => 4])->assertOk()
        ->assertJsonPath('body.expected_value', '160.00')
        ->assertJsonPath('body.unit_price', '40.00');
});

it('values Concierge, Admin AI and imported bookings the same way', function () {
    [$hotel, $reservation] = rbSetup();
    $tour = bvTour($hotel);
    $guest = Guest::withoutGlobalScope('hotel')->find($reservation->guest_id);

    (new CreateBookingTool($hotel, $guest, $reservation))->handle(new Request(['activity_id' => $tour->id, 'scheduled_for' => '2026-10-07', 'pax' => 3]));
    aatCall(aatTool(adminOfHotel($hotel), 'CreateActivityBookingTool'), ['guest' => abGuest($hotel)->id, 'activity' => $tour->id, 'scheduled_for' => '2026-10-07', 'pax' => 3]);
    app(BookingService::class)->create([
        'hotel_id' => $hotel->id, 'guest_id' => $guest->id, 'activity_id' => $tour->id, 'item_name' => $tour->name, 'pax' => 3,
        'scheduled_date' => '2026-09-01', 'charge_model' => ChargeModel::FOLIO->value, 'origin' => 'import', 'from_import' => true,
    ]);

    expect(Booking::withoutGlobalScope('hotel')->where('activity_id', $tour->id)->pluck('expected_value')->all())->toBe(['120.00', '120.00', '120.00']);
});

it('keeps a calculated value in the currency of its price', function () {
    $hotel = avHotel();
    $tour = bvTour($hotel, ['currency' => 'EUR']);

    bvDesk($this, $hotel, $tour, ['currency' => 'USD'])->assertCreated()->assertJsonPath('body.currency', 'EUR');
    bvDesk($this, $hotel, $tour, ['currency' => 'USD', 'expected_value' => 100])->assertCreated()->assertJsonPath('body.currency', 'USD');
    bvDesk($this, $hotel, null, ['item_name' => 'Private dinner'])->assertCreated()->assertJsonPath('body.currency', $hotel->currency);
});
