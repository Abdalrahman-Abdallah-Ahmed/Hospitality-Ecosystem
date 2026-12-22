<?php

use App\Ai\Tools\CreateBookingTool;
use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\ConciergeBookingNotification;
use App\Services\BookingService;
use App\Services\CreationNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/*
| Staff hear about the bookings guests make in chat (spec 048, FR-023 to
| FR-026).
*/

uses(RefreshDatabase::class);

/**
 * @return array{0: Hotel, 1: User, 2: callable(array): string} the hotel, an employee who handles bookings, and a guest's booking request
 */
function cnSetup(string $mode): array
{
    [, $hotel] = gsHotel();
    $hotel->forceFill(['settings' => ['bookings' => ['confirmation_mode' => $mode]]])->save();
    $guest = gsGuest($hotel);
    $reservation = gsInHouse($hotel, $guest);
    $activity = abActivity($hotel, ['name' => 'Kayak tour']);
    $employee = fdEmployee($hotel, [Permission::BOOKINGS_UPDATE_STATUS]);

    return [$hotel, $employee, fn (array $args = []) => gsRunTool(new CreateBookingTool($hotel, $guest, $reservation), [
        'activity_id' => $activity->id, 'scheduled_for' => now()->addDays(2)->toDateString(), 'pax' => 2, ...$args,
    ])];
}

/** @return list<string> the channels a user would get the notice on */
function cnChannels(User $user): array
{
    $sent = Notification::sent($user, ConciergeBookingNotification::class);

    return $sent->isEmpty() ? [] : $sent->first()->via($user->fresh());
}

it('asks staff to answer a waiting booking, in the app and by email', function () {
    Notification::fake();
    [$hotel, $employee, $book] = cnSetup('staff_approval');
    $viewer = fdEmployee($hotel, [Permission::BOOKINGS_VIEW]);
    [, $other] = gsHotel();
    $stranger = fdEmployee($other, [Permission::BOOKINGS_UPDATE_STATUS]);

    $book();
    $booking = Booking::sole();

    Notification::assertSentTo($employee, ConciergeBookingNotification::class, fn ($notice) => $notice->kind() === NotificationKind::BOOKING_APPROVAL_NEEDED
        && str_contains($notice->title(), $booking->reference)
        && $notice->link() === ['resource' => 'bookings', 'id' => $booking->id]);
    Notification::assertNotSentTo([$viewer, $stranger], ConciergeBookingNotification::class);
    expect(cnChannels($employee))->toBe(['database', 'mail']);
});

it('tells staff about a booking confirmed at once, by email only when they chose it', function () {
    Notification::fake();
    [$hotel, $employee, $book] = cnSetup('instant');
    $keen = fdEmployee($hotel, [Permission::BOOKINGS_UPDATE_STATUS]);
    NotificationPreference::create(['user_id' => $keen->id, 'kind' => NotificationKind::BOOKING_CONCIERGE_CONFIRMED, 'email' => true]);

    $book();

    Notification::assertSentTo($employee, ConciergeBookingNotification::class, fn ($notice) => $notice->kind() === NotificationKind::BOOKING_CONCIERGE_CONFIRMED);
    expect(cnChannels($employee))->toBe(['database'])
        ->and(cnChannels($keen))->toBe(['database', 'mail']);
});

it('sends one notice for a repeated request, and none for a desk booking or an import', function () {
    Notification::fake();
    [$hotel, $employee, $book] = cnSetup('staff_approval');

    $book();
    $book();
    abBook($hotel, abActivity($hotel), now()->addDay()->toDateString());
    abBook($hotel, abActivity($hotel), now()->subYear()->toDateString(), 1, ['from_import' => true]);

    Notification::assertSentToTimes($employee, ConciergeBookingNotification::class, 1);
});

it('stores the notice for the inbox and writes the email in both languages', function (string $locale) {
    Mail::fake();
    [, $employee, $book] = cnSetup('staff_approval');
    $book();
    $booking = Booking::sole();

    expect($employee->notifications()->sole())->type->toBe('booking.approval_needed')
        ->data->toMatchArray(['link' => ['resource' => 'bookings', 'id' => $booking->id]]);

    app()->setLocale($locale);
    $mail = (new ConciergeBookingNotification($booking, NotificationKind::BOOKING_APPROVAL_NEEDED, reminder: true))->toMail($employee);
    expect($mail->subject.implode(' ', $mail->introLines))->toContain($booking->reference)->toContain('Lina Haddad')->not->toContain('notifications.');
})->with(['en', 'ar']);

it('does not ask for an answer to a booking answered before the notice went out', function () {
    Notification::fake();
    [, $employee, $book] = cnSetup('staff_approval');
    $book();
    $booking = Booking::sole();
    $notice = new ConciergeBookingNotification($booking, NotificationKind::BOOKING_APPROVAL_NEEDED);
    expect($notice->shouldSend($employee, 'database'))->toBeTrue();

    app(BookingService::class)->confirm($booking);

    expect($notice->shouldSend($employee, 'database'))->toBeFalse();
});

it('keeps the booking when staff cannot be told', function () {
    [, , $book] = cnSetup('staff_approval');
    $this->mock(CreationNotificationService::class)->shouldReceive('conciergeBookingCreated')->andThrow(new RuntimeException('Mail down'));

    expect($book())->toContain('NOT confirmed')->and(Booking::count())->toBe(1);
});
