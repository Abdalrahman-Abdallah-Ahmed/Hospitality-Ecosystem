<?php

use App\Enums\BookingUpdateKind;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Notifications\BookingUpdateNotification;
use App\Notifications\GuestRequestNoticeNotification;
use App\Services\BookingCancellationService;
use App\Support\Audit\EventLogger;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Staff's answer to a guest's cancellation request is a booking update (spec
| 048, FR-017): it follows the hotel's switches, shows on the booking, and is
| sent once. The task's own guest notice is not used for it any more.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

/**
 * A guest's booking on a sunset cruise in two days, which they asked the
 * Concierge to cancel. They wrote 2 hours ago, so the window is open.
 *
 * @return array{0: User, 1: Hotel, 2: Booking, 3: Task}
 */
function gsCancellationRequested(array $guestAttributes = []): array
{
    [$admin, $hotel] = gsHotel();
    $guest = gsGuest($hotel, $guestAttributes);
    $activity = abActivity($hotel, ['name' => 'Sunset cruise', 'daily_capacity' => 6]);
    $booking = abBook($hotel, $activity, now()->addDays(2)->toDateString(), 2, ['guest_id' => $guest->id]);

    if ($guest->phone_number) {
        gsInbound(PhoneNumber::digits($guest->phone_number), now()->subHours(2));
    }

    ['task' => $task] = EventLogger::asAiAgent(fn () => app(BookingCancellationService::class)->request($booking, $guest, 'Flight changed'));

    return [$admin, $hotel, $booking, $task];
}

/** One message on each channel, and nothing recorded on the task. */
function gsToldOnce(object $whatsApp, Task $task): void
{
    expect($whatsApp->sent)->toHaveCount(1)
        ->and($task->fresh()->guest_notice_status)->toBeNull();
    Notification::assertSentOnDemandTimes(BookingUpdateNotification::class, 1);
    Notification::assertSentOnDemandTimes(GuestRequestNoticeNotification::class, 0);
}

it('tells the guest the booking is cancelled when staff approve the request', function () {
    $whatsApp = gsFakeWhatsApp();
    [$admin, , $booking, $task] = gsCancellationRequested();

    fdPost($this, $admin, "/api/booking/{$booking->id}/cancellation-request/approve", ['reason' => 'Flight proof seen', 'guest_note' => 'Safe travels'])
        ->assertOk()
        ->assertJsonPath('body.guest_update.kind', 'cancelled_on_request');

    gsToldOnce($whatsApp, $task);
    expect($whatsApp->sent[0]['text'])->toContain('cancelled as you asked')
        ->toContain('Sunset cruise')
        ->toContain($booking->reference)
        ->toContain($booking->scheduled_date->toDateString())
        ->toContain('Safe travels')
        ->not->toContain('Flight proof');
});

it('tells the guest the booking stands, with the staff note, when staff decline', function () {
    $whatsApp = gsFakeWhatsApp();
    [$admin, , $booking, $task] = gsCancellationRequested();

    fdPost($this, $admin, "/api/booking/{$booking->id}/cancellation-request/decline", [
        'note' => 'The boat is fully paid by your tour operator',
    ])->assertOk();

    fdGet($this, $admin, "/api/task/{$task->id}")->assertOk()->assertJsonPath('body.booking_id', $booking->id);

    gsToldOnce($whatsApp, $task);
    expect($whatsApp->sent[0]['text'])->toContain('still in place')
        ->toContain('The boat is fully paid by your tour operator')
        ->and($booking->fresh()->guestUpdate->kind)->toBe(BookingUpdateKind::CANCELLATION_DECLINED);
});

it('sends one message when staff cancel the booking directly while a request is open', function () {
    $whatsApp = gsFakeWhatsApp();
    [$admin, , $booking, $task] = gsCancellationRequested();

    fdPost($this, $admin, "/api/booking/{$booking->id}/status", ['status' => 'cancelled', 'reason' => 'At the desk'])->assertOk();

    gsToldOnce($whatsApp, $task);
    expect($whatsApp->sent[0]['text'])->toContain('cancelled as you asked')->not->toContain('At the desk');
});

it('uses email alone when the window has closed', function () {
    $whatsApp = gsFakeWhatsApp();
    [$admin, , $booking] = gsCancellationRequested();
    WhatsAppInboundMessage::query()->update(['created_at' => now()->subHours(30)]);

    fdPost($this, $admin, "/api/booking/{$booking->id}/cancellation-request/decline", ['note' => 'Non-refundable'])->assertOk();

    expect($whatsApp->attempts)->toBe(0);
    Notification::assertSentOnDemand(BookingUpdateNotification::class,
        fn ($notification) => str_contains($notification->text, 'Non-refundable'));
});

it('does not fall back to email the hotel switched off', function () {
    gsFakeWhatsApp();
    [$admin, $hotel, $booking] = gsCancellationRequested();
    $hotel->forceFill(['settings' => ['bookings' => ['guest_email_updates' => false]]])->save();
    WhatsAppInboundMessage::query()->update(['created_at' => now()->subHours(30)]);

    fdPost($this, $admin, "/api/booking/{$booking->id}/cancellation-request/approve")->assertOk();

    Notification::assertSentOnDemandTimes(BookingUpdateNotification::class, 0);
    expect($booking->fresh()->guestUpdate->reason())->toBe('window_closed');
});

it('records no_contact for a guest with neither phone nor email', function () {
    gsFakeWhatsApp();
    [$admin, , $booking] = gsCancellationRequested(['phone_number' => null, 'email' => null]);

    fdPost($this, $admin, "/api/booking/{$booking->id}/cancellation-request/approve")->assertOk();

    expect($booking->fresh()->guestUpdate->reason())->toBe('no_contact');
});
