<?php

use App\Ai\Tools\CreateGuestServiceRequestTool;
use App\Enums\ProactiveTrigger;
use App\Jobs\SendGuestRequestNoticeJob;
use App\Jobs\SendReservationVoucherEmailJob;
use App\Mail\ReservationVoucherMail;
use App\Models\Task;
use App\Models\VoucherEmailRequest;
use App\Notifications\BookingUpdateNotification;
use App\Notifications\GuestRequestNoticeNotification;
use App\Services\BookingService;
use App\Services\Proactive\ProactiveMessageRenderer;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/*
| Spec 053, FR-022: a staff member's language never changes what a guest
| receives. Each case sets the request's language to the other one.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

dataset('guest and staff languages', [
    'English guest, Arabic staff' => ['en', 'ar'],
    'Arabic guest, English staff' => ['ar', 'en'],
]);

function glArabic(string $text): bool
{
    return preg_match('/\p{Arabic}/u', $text) === 1;
}

it('tells the guest about a booking in the guest\'s language', function (string $guestLanguage, string $staffLanguage) {
    $whatsApp = gsFakeWhatsApp();
    $hotel = avHotel();
    $guest = gsGuest($hotel, ['preferred_language' => $guestLanguage]);
    gsInbound(PhoneNumber::digits($guest->phone_number), now()->subHours(2));
    $booking = abBook($hotel, abActivity($hotel, ['name' => 'Kayak tour']), now()->addDays(2)->format('Y-m-d').' 10:00', 1, ['guest_id' => $guest->id]);

    app()->setLocale($staffLanguage);
    app(BookingService::class)->confirm($booking);

    expect($whatsApp->sent)->toHaveCount(1)
        ->and(glArabic($whatsApp->sent[0]['text']))->toBe($guestLanguage === 'ar');

    Notification::assertSentOnDemand(BookingUpdateNotification::class, fn ($mail) => $mail->locale === $guestLanguage);
})->with('guest and staff languages');

it('tells the guest about a finished request in the guest\'s language', function (string $guestLanguage, string $staffLanguage) {
    $whatsApp = gsFakeWhatsApp();
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel, ['preferred_language' => $guestLanguage]);
    $reservation = gsInHouse($hotel, $guest);
    // Outside the WhatsApp window, so the notice goes by email.
    gsRunTool(new CreateGuestServiceRequestTool($guest, $hotel, $reservation), ['kind' => 'service_request', 'title' => 'Extra pillows', 'description' => 'Two']);
    $task = Task::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole();

    Queue::fake();
    $task->forceFill(['status' => 'completed'])->save();
    app()->setLocale($staffLanguage);
    app()->call([new SendGuestRequestNoticeJob($task->id), 'handle']);

    expect($whatsApp->sent)->toBeEmpty();
    Notification::assertSentOnDemand(
        GuestRequestNoticeNotification::class,
        fn ($mail) => $mail->locale === $guestLanguage && glArabic($mail->text) === ($guestLanguage === 'ar'),
    );
})->with('guest and staff languages');

it('writes a proactive message in the guest\'s language', function (string $guestLanguage, string $staffLanguage) {
    $hotel = avHotel();
    $guest = gsGuest($hotel, ['preferred_language' => $guestLanguage, 'first_name' => 'Sam']);
    $booking = abBook($hotel, abActivity($hotel, ['name' => 'Snorkeling']), now()->addDays(1)->format('Y-m-d').' 10:00', 1, ['guest_id' => $guest->id]);

    app()->setLocale($staffLanguage);
    $rendered = app(ProactiveMessageRenderer::class)->render(ProactiveTrigger::UPCOMING_ACTIVITY, $guest, $hotel, null, $booking);

    expect($rendered['locale'])->toBe($guestLanguage)
        ->and(glArabic($rendered['body']))->toBe($guestLanguage === 'ar');
})->with('guest and staff languages');

it('emails a voucher in the guest\'s language', function (string $guestLanguage, string $staffLanguage) {
    Queue::fake();
    Mail::fake();
    $hotel = avHotel();
    $reservation = vcReservation($hotel, primary: ['preferred_language' => $guestLanguage]);
    $id = vcPost($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}/voucher/email", ['request_key' => (string) Str::uuid()])->json('body.id');

    app()->setLocale($staffLanguage);
    app()->call([new SendReservationVoucherEmailJob($id), 'handle']);

    expect(VoucherEmailRequest::find($id)->language->value)->toBe($guestLanguage);
    Mail::assertSent(ReservationVoucherMail::class, fn (ReservationVoucherMail $mail) => glArabic($mail->subjectLine()) === ($guestLanguage === 'ar'));
})->with('guest and staff languages');
