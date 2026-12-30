<?php

use App\Ai\Tools\CreateReservationTool;
use App\Models\Reservation;
use App\Models\Sale;
use App\Support\Reservations\ReservationCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
/*
| Every place money enters takes only the hotel's currencies (spec 052), and
| keeps a record's own after the hotel stops accepting it.
*/
use Laravel\Ai\Tools\Request;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** A hotel in EGP that also takes USD. */
function cwHotel(): array
{
    [$hotel, $type, $rooms] = fdHotel(2);
    $hotel->update(['currency' => 'EGP', 'accepted_currencies' => ['USD']]);

    return [$hotel->fresh(), $type, $rooms, adminOfHotel($hotel)];
}

function cwReservation($test, $admin, $hotel, $type, array $payload = [])
{
    return fdPost($test, $admin, '/api/reservation', [
        'hotel_id' => $hotel->id, 'reservation_id' => 'RES-'.uniqid(), 'guest_id' => abGuest($hotel)->id,
        'arrival_date' => now()->addWeek()->toDateString(), 'departure_date' => now()->addDays(9)->toDateString(),
        'reservation_value' => 600, 'rooms' => [['room_type_id' => $type->id]], ...$payload,
    ]);
}

const CW_REFUSED = "GBP is not one of this hotel's currencies. Add it in Settings.";

it('gives a reservation the hotel currency when none is given', function () {
    [$hotel, $type, , $admin] = cwHotel();

    cwReservation($this, $admin, $hotel, $type)->assertCreated()->assertJsonPath('body.currency', 'EGP');
    cwReservation($this, $admin, $hotel, $type, ['currency' => 'USD'])->assertCreated()->assertJsonPath('body.currency', 'USD');
});

it('refuses a currency the hotel does not take on a reservation', function () {
    [$hotel, $type, , $admin] = cwHotel();

    cwReservation($this, $admin, $hotel, $type, ['currency' => 'GBP'])->assertUnprocessable()->assertJsonPath('errors.currency.0', CW_REFUSED);
    $id = cwReservation($this, $admin, $hotel, $type)->assertCreated()->json('body.id');
    abPatch($this, $admin, "/api/reservation/{$id}", ['currency' => 'GBP'])->assertUnprocessable()->assertJsonValidationErrors('currency');

    $answer = (string) (new CreateReservationTool($hotel))->handle(new Request([
        'guest_phone' => '+201001234567', 'arrival_date' => now()->addWeek()->toDateString(), 'departure_date' => now()->addDays(9)->toDateString(),
        'rooms' => [['room_type' => $type->name, 'quantity' => 1]], 'currency' => 'GBP',
    ]));

    expect($answer)->toBe(CW_REFUSED)->and(Reservation::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps a removed currency on the reservation that has it', function () {
    [$hotel, $type, , $admin] = cwHotel();
    $id = cwReservation($this, $admin, $hotel, $type, ['currency' => 'USD'])->json('body.id');
    $hotel->update(['accepted_currencies' => []]);

    abPatch($this, $admin, "/api/reservation/{$id}", ['currency' => 'USD', 'special_requests' => 'Late'])->assertOk();
    fdPost($this, $admin, "/api/reservation/{$id}/payments", ['amount' => 100])->assertCreated()->assertJsonPath('body.currency', 'USD');
    cwReservation($this, $admin, $hotel, $type, ['currency' => 'USD'])->assertUnprocessable();
});

it('refuses a currency the hotel does not take on a sale', function () {
    [$hotel, , , $admin] = cwHotel();
    $sale = ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3];

    fdPost($this, $admin, '/api/sales', [...$sale, 'currency' => 'GBP'])->assertUnprocessable()->assertJsonPath('errors.currency.0', CW_REFUSED);
    fdPost($this, $admin, '/api/sales', $sale)->assertCreated()->assertJsonPath('body.currency', 'EGP');
    fdPost($this, $admin, '/api/sales', [...$sale, 'currency' => 'usd'])->assertCreated()->assertJsonPath('body.currency', 'USD');

    Storage::fake('local');
    $errors = iuRun($admin, 'sales', slCsv([slRow('R-1', ['currency' => 'GBP']), slRow('R-2', ['currency' => 'USD'])]))
        ->assertJsonPath('body.status', 'failed')->json('body.result.errors');

    expect(array_column($errors, 'message', 'row'))->toBe([2 => CW_REFUSED])->and(Sale::withoutGlobalScopes()->count())->toBe(2);
});

it('takes no currency for an activity or a booking, and reprices in the hotel\'s', function () {
    [$hotel, , , $admin] = cwHotel();
    $old = abActivity($hotel, ['currency' => 'EUR']);

    fdPost($this, $admin, '/api/activity', ['hotel_id' => $hotel->id, 'name' => 'Dive', 'price' => 60, 'currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    fdPost($this, $admin, '/api/activity', ['hotel_id' => $hotel->id, 'name' => 'Dive', 'price' => 60])->assertCreated()->assertJsonPath('body.currency', 'EGP');
    abPatch($this, $admin, "/api/activity/{$old->id}", ['currency' => 'EGP'])->assertUnprocessable();
    abPatch($this, $admin, "/api/activity/{$old->id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('body.currency', 'EUR');
    abPatch($this, $admin, "/api/activity/{$old->id}", ['price' => 900])->assertOk()->assertJsonPath('body.currency', 'EGP');

    fdPost($this, $admin, '/api/booking', [
        'guest_id' => abGuest($hotel)->id, 'activity_id' => $old->id, 'scheduled_date' => now()->addWeek()->toDateString(),
        'charge_model' => 'pay_on_site', 'currency' => 'USD',
    ])->assertUnprocessable()->assertJsonValidationErrors('currency');
});

it('pays a booking in its own currency whatever is sent', function () {
    [$hotel, , , $admin] = cwHotel();
    $booking = slBooking($hotel, ['currency' => 'EUR']);

    fdPost($this, $admin, "/api/booking/{$booking->id}/pay", ['currency' => 'USD'])->assertCreated()->assertJsonPath('body.currency', 'EUR');
});

it('refuses a removed currency again on a reservation that moves to another', function () {
    [$hotel, $type, , $admin] = cwHotel();
    $id = cwReservation($this, $admin, $hotel, $type, ['currency' => 'USD'])->json('body.id');
    $hotel->update(['accepted_currencies' => []]);

    expect(fn () => ReservationCreator::update(Reservation::withoutGlobalScopes()->findOrFail($id), ['currency' => 'GBP'], null))
        ->toThrow(ValidationException::class);
});

it('keeps a restored reservation in its own currency when none is named', function () {
    [$hotel, $type, , $admin] = cwHotel();
    $id = cwReservation($this, $admin, $hotel, $type, ['reservation_id' => 'RES-BACK', 'currency' => 'USD'])->json('body.id');
    ReservationCreator::delete(Reservation::withoutGlobalScopes()->findOrFail($id));
    $hotel->update(['accepted_currencies' => []]);

    $answer = (string) (new CreateReservationTool($hotel))->handle(new Request([
        'reservation_code' => 'RES-BACK', 'guest_phone' => '+201001234567',
        'arrival_date' => now()->addWeek()->toDateString(), 'departure_date' => now()->addDays(9)->toDateString(),
        'rooms' => [['room_type' => $type->name, 'quantity' => 1]],
    ]));

    expect(Reservation::withoutGlobalScopes()->findOrFail($id))->currency->toBe('USD')->deleted_at->toBeNull();
});
