<?php

use App\Models\Sale;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('refuses to edit or delete a sale', function () {
    $sale = makeSale(avHotel());

    expect(fn () => $sale->update(['amount' => 70]))->toThrow(RuntimeException::class, 'never edited')
        ->and(fn () => $sale->fresh()->delete())->toThrow(RuntimeException::class, 'never deleted')
        ->and($sale->fresh()->amount)->toBe('60.00');
});

it('refuses to change a voided sale again', function () {
    $sale = makeSale(avHotel(), ['voided' => true]);

    expect(fn () => $sale->forceFill(['void_reason' => 'Another'])->save())->toThrow(RuntimeException::class)
        ->and(fn () => $sale->fresh()->forceFill(['voided_at' => null, 'void_reason' => null])->save())->toThrow(RuntimeException::class)
        ->and($sale->fresh()->void_reason)->toBe('Entered twice');
});

it('refuses in the database an amount of zero and a void with no reason', function () {
    $hotel = avHotel();
    $sale = makeSale($hotel);

    expect(fn () => DB::transaction(fn () => makeSale($hotel, ['amount' => 0])))->toThrow(QueryException::class, 'sales_amount_positive')
        ->and(fn () => DB::transaction(fn () => $sale->forceFill(['voided_at' => now()])->save()))->toThrow(QueryException::class, 'sales_void_has_reason');
});

it('allows one sale that is not voided for each booking', function () {
    $hotel = avHotel();
    $booking = wp5Booking($hotel, ['guest_id' => abGuest($hotel)->id]);
    $first = makeSale($hotel, ['booking_id' => $booking->id]);

    expect(fn () => DB::transaction(fn () => makeSale($hotel, ['booking_id' => $booking->id])))->toThrow(UniqueConstraintViolationException::class);

    $first->forceFill(['voided_at' => now(), 'void_reason' => 'Wrong amount'])->save();
    $second = makeSale($hotel, ['booking_id' => $booking->id]);

    expect($booking->fresh()->activeSale->id)->toBe($second->id)
        ->and(Sale::where('booking_id', $booking->id)->count())->toBe(2);
});

it('ties the rooms category to a reservation, and pays one thing at a time', function () {
    [$hotel, $type] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [null]);
    $booking = slBooking($hotel);
    $refused = fn (array $attributes, string $check) => expect(fn () => DB::transaction(fn () => makeSale($hotel, $attributes)))
        ->toThrow(QueryException::class, $check);

    $refused(['category' => 'rooms'], 'sales_rooms_has_reservation');
    $refused(['reservation_id' => $reservation->id, 'category' => 'other'], 'sales_rooms_has_reservation');
    $refused(['reservation_id' => $reservation->id, 'booking_id' => $booking->id], 'sales_one_thing_paid');

    expect(makeSale($hotel, ['reservation_id' => $reservation->id])->reservation->id)->toBe($reservation->id);
});

it('still lets a whole hotel with reservation payments be removed', function () {
    [$hotel, $type] = fdHotel(1);
    makeSale($hotel, ['reservation_id' => fdBook($hotel, $type, [null])->id]);

    $hotel->forceDelete();

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
});
