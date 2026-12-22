<?php

use App\Enums\BookingUpdateKind;
use App\Enums\BookingUpdateStatus;
use App\Jobs\SendBookingUpdateJob;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\Hotel;
use App\Services\BookingCancellationService;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| Which booking changes a guest is told about, and what replaces what before
| it is sent (spec 048, research R4 and R6). The send job never runs here.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Queue::fake();
});

/**
 * @return array{0: Hotel, 1: Booking} a guest's booking three days ahead at 10:00
 */
function buBooking(array $attributes = []): array
{
    $hotel = avHotel();
    $activity = abActivity($hotel, ['name' => 'Kayak tour', 'daily_capacity' => 10]);

    return [$hotel, abBook($hotel, $activity, now()->addDays(3)->format('Y-m-d').' 10:00', 2, [
        'guest_id' => gsGuest($hotel)->id,
        ...$attributes,
    ])];
}

/** @return Collection<int, BookingUpdate> what the guest is still to be told */
function buUnsent(Booking $booking): Collection
{
    return BookingUpdate::where('booking_id', $booking->id)->where('status', 'pending')->orderBy('id')->get();
}

function buAt(int $days, string $time = '10:00'): array
{
    return ['scheduled_for' => now()->addDays($days)->format('Y-m-d').' '.$time];
}

/** The message was taken by a worker, so a later change follows it. */
function buSent(Booking $booking): void
{
    BookingUpdate::where('booking_id', $booking->id)->where('status', 'pending')->update(['status' => 'told', 'whatsapp' => 'sent', 'email' => 'sent']);
}

it('records a confirmation once, however often it is repeated', function () {
    [, $booking] = buBooking();

    app(BookingService::class)->confirm($booking);
    app(BookingService::class)->confirm($booking->fresh());

    expect(buUnsent($booking)->sole()->kind)->toBe(BookingUpdateKind::CONFIRMED);
    Queue::assertPushed(SendBookingUpdateJob::class, 1);
});

it('says declined for a booking that waited for staff, and cancelled for any other', function (bool $waited, BookingUpdateKind $kind) {
    [, $booking] = buBooking();
    $booking->forceFill(['approval_requested_at' => $waited ? now() : null])->save();

    app(BookingService::class)->cancel($booking, 'Boat in repair', guestNote: ' Sorry about that ');

    expect(buUnsent($booking)->sole())
        ->kind->toBe($kind)
        ->guest_note->toBe('Sorry about that');
})->with([
    'waiting' => [true, BookingUpdateKind::DECLINED],
    'desk booking' => [false, BookingUpdateKind::CANCELLED],
]);

it('says cancelled for a booking staff had approved', function () {
    [, $booking] = buBooking();
    $booking->forceFill(['approval_requested_at' => now()])->save();
    app(BookingService::class)->confirm($booking);
    buSent($booking);

    app(BookingService::class)->cancel($booking, 'Storm');

    expect(buUnsent($booking)->sole()->kind)->toBe(BookingUpdateKind::CANCELLED);
});

it('answers a guest who asked to cancel, whichever way staff cancel it', function (bool $direct) {
    [, $booking] = buBooking();
    $booking->forceFill(['approval_requested_at' => now()])->save();
    app(BookingCancellationService::class)->request($booking, $booking->guest, 'Flight changed');

    $direct
        ? app(BookingService::class)->cancel($booking, 'At the desk')
        : app(BookingCancellationService::class)->approve($booking, null, 'See you next time');

    expect(buUnsent($booking)->sole())
        ->kind->toBe(BookingUpdateKind::CANCELLED_ON_REQUEST)
        ->guest_note->toBe($direct ? null : 'See you next time');
})->with(['directly' => true, 'by approving' => false]);

it('passes on the note when staff decline a cancellation request', function () {
    [, $booking] = buBooking();
    app(BookingCancellationService::class)->request($booking, $booking->guest, null);

    app(BookingCancellationService::class)->decline($booking, 'Already paid to the boat');

    expect(buUnsent($booking)->sole())
        ->kind->toBe(BookingUpdateKind::CANCELLATION_DECLINED)
        ->guest_note->toBe('Already paid to the boat');
});

it('records a move of the date, the time or the activity', function (string $what) {
    [$hotel, $booking] = buBooking();

    app(BookingService::class)->update($booking, match ($what) {
        'date' => buAt(4),
        'time' => buAt(3, '15:00'),
        'activity' => ['activity_id' => abActivity($hotel, ['name' => 'Dive'])->id],
    });

    expect(buUnsent($booking)->sole())
        ->kind->toBe(BookingUpdateKind::MOVED)
        ->previous_schedule->toMatchArray(['item_name' => 'Kayak tour', 'date' => now()->addDays(3)->toDateString(), 'time' => '10:00']);
})->with(['date', 'time', 'activity']);

it('records nothing for a change the guest need not hear about', function () {
    [$hotel, $booking] = buBooking();
    $service = app(BookingService::class);

    $service->update($booking, ['pax' => 3, 'notes' => 'By the window', 'expected_value' => 10]);
    $service->update($booking, buAt(3));
    $this->travel(3)->days();
    $service->markNoShow($booking);
    $service->realise($booking);

    abBook($hotel, abActivity($hotel), now()->subYear()->toDateString(), 1, ['from_import' => true, 'status' => 'confirmed']);

    expect(BookingUpdate::count())->toBe(0);
    Queue::assertNotPushed(SendBookingUpdateJob::class);
});

it('records nothing when staff link the booking to the guest\'s reservation', function () {
    [, $reservation, $activity] = rbSetup();
    $booking = rbBook($reservation, $activity, 2, ['reservation_id' => null]);

    app(BookingService::class)->update($booking, ['reservation_id' => $reservation->id]);

    expect($booking->fresh()->reservation_id)->toBe($reservation->id)
        ->and(BookingUpdate::count())->toBe(0);
});

it('records nothing once the booking\'s last day has passed, in hotel time', function () {
    $this->travelTo('2026-10-05 20:00:00');
    $hotel = avHotel('Pacific/Auckland'); // already 6 October there
    $booking = abBook($hotel, abActivity($hotel), '2026-10-06', 1, ['guest_id' => gsGuest($hotel)->id]);

    $this->travelTo('2026-10-06 10:59:00'); // still the 6th in Auckland
    app(BookingService::class)->confirm($booking);
    expect(BookingUpdate::count())->toBe(1);

    $this->travelTo('2026-10-06 12:00:00'); // the 7th
    app(BookingService::class)->cancel($booking, 'Late paperwork');
    expect(BookingUpdate::where('kind', 'cancelled')->count())->toBe(0);
});

it('records nothing when the change is rolled back', function () {
    [, $booking] = buBooking();

    rescue(fn () => DB::transaction(function () use ($booking) {
        app(BookingService::class)->confirm($booking);

        throw new RuntimeException('Something else failed');
    }), report: false);

    expect(BookingUpdate::count())->toBe(0);
});

it('sends one message for two quick moves, compared with what the guest knew', function () {
    [, $booking] = buBooking();

    app(BookingService::class)->update($booking, buAt(4));
    app(BookingService::class)->update($booking, buAt(5));

    expect(buUnsent($booking)->sole()->previous_schedule['date'])->toBe(now()->addDays(3)->toDateString())
        ->and(BookingUpdate::where('status', 'superseded')->count())->toBe(1);
});

it('sends nothing for a booking moved back before the guest heard, and shows the earlier message again', function () {
    [, $booking] = buBooking();
    app(BookingService::class)->confirm($booking);
    buSent($booking);

    app(BookingService::class)->update($booking, buAt(4));
    app(BookingService::class)->update($booking, buAt(3));

    expect(buUnsent($booking))->toBeEmpty()
        ->and($booking->fresh()->guestUpdate)
        ->kind->toBe(BookingUpdateKind::CONFIRMED)
        ->status->toBe(BookingUpdateStatus::TOLD);
});

it('keeps an unsent confirmation as the news when the booking also moves', function (bool $moveFirst) {
    [, $booking] = buBooking();
    $steps = [
        fn () => app(BookingService::class)->confirm($booking),
        fn () => app(BookingService::class)->update($booking, buAt(4)),
    ];

    foreach ($moveFirst ? array_reverse($steps) : $steps as $step) {
        $step();
    }

    expect(buUnsent($booking)->sole()->kind)->toBe(BookingUpdateKind::CONFIRMED);
})->with(['confirmed then moved' => false, 'moved then confirmed' => true]);

it('sends only the cancellation when the booking ends before the message went out', function () {
    [, $booking] = buBooking();
    app(BookingService::class)->confirm($booking);
    app(BookingService::class)->update($booking, buAt(4));

    app(BookingService::class)->cancel($booking, 'Storm');

    expect(buUnsent($booking)->sole()->kind)->toBe(BookingUpdateKind::CANCELLED);
});

it('keeps staff\'s unsent answer to a cancellation request when the booking then moves', function () {
    [, $booking] = buBooking();
    app(BookingCancellationService::class)->request($booking, $booking->guest, null);
    app(BookingCancellationService::class)->decline($booking, 'Try another day');

    app(BookingService::class)->update($booking, buAt(4));

    expect(buUnsent($booking)->pluck('kind')->all())->toBe([BookingUpdateKind::CANCELLATION_DECLINED, BookingUpdateKind::MOVED]);
});
