<?php

use App\Enums\BookingUpdateKind;
use App\Enums\ChargeModel;
use App\Models\BookingUpdate;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Services\BookingCancellationService;
use App\Services\NoShowService;
use App\Services\StayLifecycleService;
use App\Support\Reservations\ReservationCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| A reservation that ends takes its activity bookings with it, and each guest
| is told once about their own (spec 048, FR-011).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Sleep::fake();
});

function reEnd(Reservation $reservation, string $how): void
{
    match ($how) {
        'cancelled' => ReservationCreator::update($reservation, ['status' => 'cancelled'], null),
        'no-show' => app(NoShowService::class)->markReservation($reservation),
        'deleted' => ReservationCreator::delete($reservation),
        'left early' => tap(fdStays($reservation)[0], function ($stay) {
            app(StayLifecycleService::class)->checkIn($stay);
            app(StayLifecycleService::class)->checkOut($stay->fresh());
        }),
    };
}

it('sends one message listing every booking that ended', function (string $how) {
    $whatsApp = gsFakeWhatsApp();
    [, $reservation, $activity] = rbSetup();
    $reservation->guest->update(['phone_number' => '+201001234567', 'email' => null]);
    gsInbound('201001234567', now()->subHour());
    $bookings = [rbBook($reservation, $activity, 1), rbBook($reservation, $activity, 2), rbBook($reservation, $activity, 3)];
    $prepaid = rbBook($reservation, $activity, 3, ['charge_model' => ChargeModel::PREPAID->value]);

    reEnd($reservation, $how);

    expect($whatsApp->sent)->toHaveCount(1);
    $text = $whatsApp->sent[0]['text'];

    foreach ($bookings as $booking) {
        expect($text)->toContain($booking->reference)
            ->and($booking->fresh()->guestUpdate)
            ->kind->toBe(BookingUpdateKind::RESERVATION_ENDED)
            ->status->value->toBe('told');
    }

    expect($text)->not->toContain($prepaid->reference)
        ->and($prepaid->fresh()->guestUpdate)->toBeNull();
})->with(['cancelled', 'no-show', 'deleted', 'left early']);

it('tells each guest only about their own bookings', function () {
    $whatsApp = gsFakeWhatsApp();
    [$hotel, $reservation, $activity] = rbSetup();
    $reservation->guest->update(['phone_number' => '+201001234567']);
    $companion = gsGuest($hotel, ['phone_number' => '+201007654321']);
    ReservationGuest::create(['hotel_id' => $hotel->id, 'reservation_id' => $reservation->id, 'guest_id' => $companion->id]);
    gsInbound('201001234567', now()->subHour());
    gsInbound('201007654321', now()->subHour());
    $own = rbBook($reservation, $activity, 1);
    $theirs = rbBook($reservation, $activity, 2, ['guest_id' => $companion->id]);

    reEnd($reservation, 'cancelled');

    $texts = collect($whatsApp->sent)->pluck('text', 'to');
    expect($texts)->toHaveCount(2)
        ->and($texts['201001234567'])->toContain($own->reference)->not->toContain($theirs->reference)
        ->and($texts['201007654321'])->toContain($theirs->reference)->not->toContain($own->reference);
});

it('sends nothing extra for a cancellation request that was open', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $reservation, $activity] = rbSetup();
    $reservation->guest->update(['phone_number' => '+201001234567']);
    gsInbound('201001234567', now()->subHour());
    $booking = rbBook($reservation, $activity, 1);
    app(BookingCancellationService::class)->request($booking, $reservation->guest->fresh(), 'Changed plans');

    reEnd($reservation, 'cancelled');

    expect($whatsApp->sent)->toHaveCount(1)
        ->and(BookingUpdate::sole()->kind)->toBe(BookingUpdateKind::RESERVATION_ENDED);
});

it('sends nothing when no booking was cancelled', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $reservation] = rbSetup();

    reEnd($reservation, 'cancelled');

    expect($whatsApp->attempts)->toBe(0)->and(BookingUpdate::count())->toBe(0);
});
