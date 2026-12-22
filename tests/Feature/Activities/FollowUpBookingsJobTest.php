<?php

use App\Enums\Permission;
use App\Jobs\FollowUpBookingsJob;
use App\Jobs\SendBookingUpdateJob;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\Hotel;
use App\Models\User;
use App\Notifications\ConciergeBookingNotification;
use App\Services\Bookings\BookingUpdates;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| Bookings nobody is waiting on a request for (spec 048): messages whose job
| was lost, and bookings that still wait for staff.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Queue::fake();
});

function fuRun(): void
{
    app()->call([new FollowUpBookingsJob, 'handle']);
}

/** A confirmed booking whose message was never picked up. */
function fuUnsent(?Hotel $hotel = null): Booking
{
    $hotel ??= avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->addDays(3)->toDateString(), 1, ['guest_id' => gsGuest($hotel)->id]);

    return app(BookingService::class)->confirm($booking);
}

it('closes a message left unsent for 15 minutes, and never sends it late', function () {
    $whatsApp = gsFakeWhatsApp();
    $booking = fuUnsent();
    $update = $booking->guestUpdate;

    $this->travel(14)->minutes();
    fuRun();
    expect($update->fresh()->status->value)->toBe('pending');

    $this->travel(2)->minutes();
    fuRun();
    expect($update->fresh()->status->value)->toBe('not_told')
        ->and($update->fresh()->reason())->toBe('send_failed');

    app()->call([new SendBookingUpdateJob($update->batch_id, $update->guest_id), 'handle']);
    expect($whatsApp->attempts)->toBe(0);
    Notification::assertNothingSent();
});

it('keeps a message told when one channel had gone out before the worker died', function () {
    $booking = fuUnsent();
    BookingUpdate::query()->update(['status' => 'sending', 'whatsapp' => 'sent', 'email' => 'sending', 'claimed_at' => now()]);

    $this->travel(16)->minutes();
    fuRun();

    expect($booking->fresh()->guestUpdate)->status->value->toBe('told')->email->value->toBe('failed');
});

it('goes on to the next hotel when one fails', function () {
    $booking = [fuUnsent(), fuUnsent()];
    $this->travel(16)->minutes();

    $this->partialMock(BookingUpdates::class, function ($mock) {
        $real = new BookingUpdates;
        $first = true;
        $mock->shouldReceive('settleLost')->twice()->andReturnUsing(function (Hotel $hotel) use ($real, &$first) {
            if ($first) {
                $first = false;

                throw new RuntimeException('Database hiccup');
            }

            $real->settleLost($hotel);
        });
    });
    fuRun();

    expect(BookingUpdate::where('status', 'not_told')->count())->toBe(1);
});

/**
 * A guest's booking that waits for staff, made now for `$when`.
 *
 * @return array{0: Hotel, 1: Booking, 2: User} with an employee who may answer it
 */
function fuWaiting(?string $when, string $timezone = 'UTC'): array
{
    $hotel = avHotel($timezone);
    $hotel->forceFill(['settings' => ['bookings' => ['confirmation_mode' => 'staff_approval']]])->save();
    $booking = app(BookingService::class)->create([
        'hotel_id' => $hotel->id,
        'guest_id' => gsGuest($hotel)->id,
        'item_name' => 'Private dinner',
        'scheduled_for' => $when,
        'pax' => 2,
        'charge_model' => 'pay_on_site',
        'origin' => 'guest_request',
        'channel' => 'whatsapp',
        'from_concierge' => true,
    ]);

    return [$hotel, $booking, fdEmployee($hotel, [Permission::BOOKINGS_UPDATE_STATUS])];
}

function fuReminders(User $user): int
{
    return Notification::sent($user, ConciergeBookingNotification::class, fn ($notice) => $notice->reminder)->count();
}

it('is due after 6 hours, or halfway to the start when that is sooner', function (?string $when, string $due) {
    $this->travelTo('2026-10-05 08:00:00');

    expect(fuWaiting($when)[1]->fresh()->approval_reminder_at->format('Y-m-d H:i'))->toBe($due);
})->with([
    'far ahead' => ['2026-10-09 10:00', '2026-10-05 14:00'],
    'in 4 hours' => ['2026-10-05 12:00', '2026-10-05 10:00'],
    'no date' => [null, '2026-10-05 14:00'],
    'a day with no time, already begun' => ['2026-10-05', '2026-10-05 14:00'],
    'tomorrow with no time' => ['2026-10-06', '2026-10-05 14:00'],
]);

it('starts a day with no time at the hotel\'s midnight', function () {
    $this->travelTo('2026-10-05 14:00:00'); // 17:00 in Riyadh, 7 hours before its midnight

    expect(fuWaiting('2026-10-06', 'Asia/Riyadh')[1]->fresh()->approval_reminder_at->format('H:i'))->toBe('17:30');
});

it('reminds staff exactly once, and nobody hired later', function () {
    [$hotel, $booking, $employee] = fuWaiting(now()->addDays(3)->toDateString());

    $this->travel(5)->hours();
    fuRun();
    expect(fuReminders($employee))->toBe(0);

    $this->travel(2)->hours();
    fuRun();
    $hired = fdEmployee($hotel, [Permission::BOOKINGS_UPDATE_STATUS]);
    fuRun();
    $this->travel(5)->days();
    fuRun();

    expect(fuReminders($employee))->toBe(1)
        ->and(fuReminders($hired))->toBe(0)
        ->and($booking->fresh()->isAwaitingApproval())->toBeTrue();
});

it('sends no reminder once the booking was answered', function (string $answer) {
    [, $booking, $employee] = fuWaiting(now()->addDays(3)->toDateString());
    $answer === 'approved' ? app(BookingService::class)->confirm($booking) : app(BookingService::class)->cancel($booking, 'Kitchen closed');

    $this->travel(7)->hours();
    fuRun();

    expect($booking->fresh()->approval_reminder_at)->toBeNull()
        ->and(fuReminders($employee))->toBe(0);
})->with(['approved', 'declined']);

it('follows a booking that moves, until the reminder was sent', function () {
    $this->travelTo('2026-10-05 08:00:00');
    [, $booking] = fuWaiting('2026-10-09 10:00');

    app(BookingService::class)->update($booking, ['scheduled_for' => '2026-10-05 12:00']);
    expect($booking->fresh()->approval_reminder_at->format('H:i'))->toBe('10:00');

    $this->travelTo('2026-10-05 10:05:00');
    fuRun();
    app(BookingService::class)->update($booking->fresh(), ['scheduled_for' => '2026-10-08 12:00']);
    expect($booking->fresh()->approval_reminder_at)->toBeNull();
});

it('reminds nobody of a suspended or closed hotel', function (string $how) {
    [$hotel, , $employee] = fuWaiting(now()->addDays(3)->toDateString());
    $how === 'suspended' ? spSuspend($hotel) : $hotel->update(['is_active' => false]);

    $this->travel(7)->hours();
    fuRun();

    expect(fuReminders($employee))->toBe(0);
})->with(['suspended', 'inactive']);
