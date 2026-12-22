<?php

use App\Enums\BookingUpdateOutcome as Outcome;
use App\Enums\BookingUpdateStatus;
use App\Jobs\SendBookingUpdateJob;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Notifications\BookingUpdateNotification;
use App\Services\Bookings\BookingUpdates;
use App\Services\BookingService;
use App\Services\GuestContactPreferenceService;
use App\Services\WhatsAppMessageService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
| Telling the guest by WhatsApp and email (spec 048, FR-013 to FR-022). The
| queue is synchronous here, so a change sends its message at once.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $guest
 * @param  array<string, mixed>  $settings  the hotel's bookings settings
 * @return array{0: Hotel, 1: Booking} a booking whose guest wrote `$hoursAgo` hours ago
 */
function sbBooking(array $guest = [], array $settings = [], int $hoursAgo = 2): array
{
    $hotel = avHotel();
    $hotel->forceFill(['settings' => ['bookings' => $settings]])->save();
    $guest = gsGuest($hotel, $guest);

    if ($guest->phone_number) {
        gsInbound(PhoneNumber::digits($guest->phone_number), now()->subHours($hoursAgo));
    }

    $activity = abActivity($hotel, ['name' => 'Kayak tour']);

    return [$hotel, abBook($hotel, $activity, now()->addDays(2)->format('Y-m-d').' 10:00', 2, ['guest_id' => $guest->id])];
}

function sbOutcome(Booking $booking): array
{
    $update = $booking->fresh()->guestUpdate;

    return [$update->status->value, $update->whatsapp->value, $update->email->value, $update->reason()];
}

it('tells the guest once on each channel, in the guest\'s hotel', function () {
    $whatsApp = gsFakeWhatsApp();
    [$hotel, $booking] = sbBooking();

    app(BookingService::class)->confirm($booking);

    expect($whatsApp->sent)->toHaveCount(1)
        ->and($whatsApp->sent[0]['hotel_ids'])->toBe([$hotel->id])
        ->and($whatsApp->sent[0]['text'])->toContain('confirmed')->toContain($hotel->name)->toContain('Kayak tour')
        ->toContain($booking->reference)->toContain($booking->scheduled_date->toDateString())->toContain('10:00')
        ->and(sbOutcome($booking))->toBe(['told', 'sent', 'sent', null]);

    Notification::assertSentOnDemandTimes(BookingUpdateNotification::class, 1);
    Notification::assertSentOnDemand(BookingUpdateNotification::class, function ($mail) use ($whatsApp, $hotel) {
        $message = $mail->toMail((object) []);

        return $mail->text === $whatsApp->sent[0]['text'] && $message->from[1] === $hotel->name && str_contains($message->subject, 'confirmed');
    });

    expect(EventLog::where('event_type', 'booking.guest_notified')->where('subject_id', $booking->id)->sole()->changes)
        ->toMatchArray(['kind' => 'confirmed', 'status' => 'told', 'whatsapp' => 'sent', 'email' => 'sent']);
});

it('uses only the channels that are on and can reach the guest, and never one for the other', function (array $guest, array $settings, int $hoursAgo, array $outcome) {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking($guest, $settings, $hoursAgo);

    app(BookingService::class)->confirm($booking);

    expect(sbOutcome($booking))->toBe($outcome)
        ->and($whatsApp->sent)->toHaveCount($outcome[1] === 'sent' ? 1 : 0);
    Notification::assertSentOnDemandTimes(BookingUpdateNotification::class, $outcome[2] === 'sent' ? 1 : 0);
})->with([
    'window closed' => [[], [], 30, ['told', 'window_closed', 'sent', null]],
    'window closed, WhatsApp only' => [[], ['guest_email_updates' => false], 30, ['not_told', 'window_closed', 'off', 'window_closed']],
    'email only' => [[], ['guest_whatsapp_updates' => false], 2, ['told', 'off', 'sent', null]],
    'WhatsApp only' => [[], ['guest_email_updates' => false], 2, ['told', 'sent', 'off', null]],
    'both off' => [[], ['guest_whatsapp_updates' => false, 'guest_email_updates' => false], 2, ['not_told', 'off', 'off', 'channels_off']],
    'no address' => [['email' => null], [], 2, ['told', 'sent', 'no_address', null]],
    'window closed, no address' => [['email' => null], [], 30, ['not_told', 'window_closed', 'no_address', 'window_closed']],
    'no contact at all' => [['email' => null, 'phone_number' => null], [], 2, ['not_told', 'no_address', 'no_address', 'no_contact']],
]);

it('counts the guest as told when one channel fails, and keeps the change', function () {
    $whatsApp = gsFakeWhatsApp(failures: 3);
    [, $booking] = sbBooking();

    app(BookingService::class)->confirm($booking);

    expect($whatsApp->attempts)->toBe(3)
        ->and(sbOutcome($booking))->toBe(['told', 'failed', 'sent', null])
        ->and($booking->fresh()->status->value)->toBe('confirmed');
});

it('says the guest was not told when every channel fails', function () {
    gsFakeWhatsApp(failures: 3);
    [, $booking] = sbBooking(settings: ['guest_email_updates' => false]);

    app(BookingService::class)->confirm($booking);

    expect(sbOutcome($booking))->toBe(['not_told', 'failed', 'off', 'send_failed']);
});

it('does not repeat a WhatsApp call whose answer was lost', function () {
    $fake = new class extends WhatsAppMessageService
    {
        public int $attempts = 0;

        public function send(string $to, string $text): void
        {
            $this->attempts++;

            throw new ConnectionException('Timed out');
        }
    };
    app()->instance(WhatsAppMessageService::class, $fake);
    [, $booking] = sbBooking();

    app(BookingService::class)->confirm($booking);

    expect($fake->attempts)->toBe(1)->and(sbOutcome($booking)[1])->toBe('failed');
});

it('sends nothing on a second run', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();
    app(BookingService::class)->confirm($booking);
    $update = $booking->fresh()->guestUpdate;

    app()->call([new SendBookingUpdateJob($update->batch_id, $update->guest_id), 'handle']);

    expect($whatsApp->sent)->toHaveCount(1);
    Notification::assertSentOnDemandTimes(BookingUpdateNotification::class, 1);
});

it('takes over a dead worker\'s claim without repeating what may have gone out', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();
    Queue::fake();
    app(BookingService::class)->confirm($booking);
    $update = $booking->fresh()->guestUpdate;
    $run = fn () => app()->call([new SendBookingUpdateJob($update->batch_id, $update->guest_id), 'handle']);

    // Still being worked on.
    $update->update(['status' => 'sending', 'whatsapp' => 'sending', 'claimed_at' => now()->subMinutes(2)]);
    $run();
    Notification::assertNothingSent();

    $update->update(['claimed_at' => now()->subMinutes(6)]);
    $run();

    expect($whatsApp->attempts)->toBe(0)
        ->and(sbOutcome($booking))->toBe(['told', 'failed', 'sent', null]);
});

it('uses the switches as they are when the message is sent', function () {
    gsFakeWhatsApp();
    [$hotel, $booking] = sbBooking();
    Queue::fake();
    app(BookingService::class)->confirm($booking);
    $update = $booking->fresh()->guestUpdate;

    $hotel->forceFill(['settings' => ['bookings' => ['guest_whatsapp_updates' => false]]])->save();
    app()->call([new SendBookingUpdateJob($update->batch_id, $update->guest_id), 'handle']);

    expect(sbOutcome($booking))->toBe(['told', 'off', 'sent', null]);
});

it('tells a guest who asked for no offers: it is about their own booking', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();
    app(GuestContactPreferenceService::class)->optOut($booking->guest, GuestContactPreferenceService::SOURCE_GUEST);

    app(BookingService::class)->confirm($booking);

    expect($whatsApp->sent)->toHaveCount(1);
});

it('says the guest was not told when the hotel is suspended', function () {
    $whatsApp = gsFakeWhatsApp();
    [$hotel, $booking] = sbBooking();
    spSuspend($hotel);

    app(BookingService::class)->confirm($booking);

    expect($whatsApp->sent)->toBeEmpty()
        ->and(sbOutcome($booking)[0])->toBe('not_told');
    Notification::assertNothingSent();
});

it('settles the message when the job dies for good', function () {
    [, $booking] = sbBooking();
    Queue::fake();
    app(BookingService::class)->confirm($booking);
    $update = $booking->fresh()->guestUpdate;

    (new SendBookingUpdateJob($update->batch_id, $update->guest_id))->failed(new RuntimeException('Killed'));

    expect(sbOutcome($booking))->toBe(['not_told', 'failed', 'failed', 'send_failed']);
});

it('sends the guest\'s note and never the internal reason', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();

    app(BookingService::class)->cancel($booking, 'Guest was rude to staff', guestNote: 'The sea is too rough that day.');

    expect($whatsApp->sent[0]['text'])->toContain('The sea is too rough that day.')->not->toContain('rude');
    Notification::assertSentOnDemand(BookingUpdateNotification::class, fn ($mail) => str_contains($mail->text, 'too rough') && ! str_contains($mail->text, 'rude'));
});

it('writes to an Arabic speaker in Arabic', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking(['preferred_language' => 'ar']);

    app(BookingService::class)->confirm($booking);

    expect($whatsApp->sent[0]['text'])->toContain('تم تأكيد حجزك')->toContain($booking->reference)->not->toContain('booking_updates');
});

it('has every text in both languages', function () {
    $keys = fn (string $locale) => array_keys(Arr::dot(require lang_path("{$locale}/booking_updates.php")));

    expect($keys('ar'))->toBe($keys('en'));
});

it('says a moved booking is still waiting when it is', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();
    $booking->forceFill(['approval_requested_at' => now()])->save();

    app(BookingService::class)->update($booking, ['scheduled_for' => now()->addDays(3)->format('Y-m-d').' 11:00']);

    expect($whatsApp->sent[0]['text'])->toContain('11:00')->toContain('not confirmed yet');
});

it('adds the WhatsApp message to the guest\'s conversation, not as a proactive one', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $booking] = sbBooking();

    app(BookingService::class)->confirm($booking);

    $row = DB::table('agent_conversation_messages')->where('participant_id', $booking->guest_id)->sole();
    expect($row->content)->toBe($whatsApp->sent[0]['text'])
        ->and(json_decode($row->meta, true))->not->toHaveKey('proactive');
});

it('leaves a message another worker settled as it is', function () {
    [, $booking] = sbBooking();
    Queue::fake();
    app(BookingService::class)->confirm($booking);
    $stale = BookingUpdate::sole();
    BookingUpdate::query()->update(['status' => BookingUpdateStatus::TOLD, 'whatsapp' => Outcome::SENT, 'email' => Outcome::OFF]);

    app(BookingUpdates::class)->settle(collect([$stale]));

    expect(sbOutcome($booking))->toBe(['told', 'sent', 'off', null])
        ->and(EventLog::where('event_type', 'booking.guest_notified')->count())->toBe(0);
});
