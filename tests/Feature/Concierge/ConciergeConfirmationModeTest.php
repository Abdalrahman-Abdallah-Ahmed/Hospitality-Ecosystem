<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Agents\ReplyRepairAgent;
use App\Ai\Tools\CreateBookingTool;
use App\Ai\Tools\GetOwnBookingsTool;
use App\Enums\BookingStatus;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\WhatsAppInboundMessage;
use App\Services\ActivityAvailabilityService;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| How a booking a guest makes in chat is confirmed (spec 048, FR-001 to
| FR-009): at once or by staff, as the hotel chose, and told either way.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Queue::fake();
    Http::fake();
});

/**
 * @return array{0: Hotel, 1: Guest, 2: Reservation, 3: Activity} a guest in the house, and an activity for 4 a day
 */
function cmGuest(string $mode = 'instant'): array
{
    [, $hotel] = gsHotel();
    cmMode($hotel, $mode);
    $guest = gsGuest($hotel);
    $reservation = gsInHouse($hotel, $guest);

    return [$hotel, $guest, $reservation, abActivity($hotel, ['name' => 'Kayak tour', 'daily_capacity' => 4])];
}

function cmMode(Hotel $hotel, string $mode): void
{
    $hotel->forceFill(['settings' => ['bookings' => ['confirmation_mode' => $mode]]])->save();
}

function cmBook(Hotel $hotel, Guest $guest, Reservation $reservation, array $args): string
{
    return gsRunTool(new CreateBookingTool($hotel, $guest, $reservation), [
        'scheduled_for' => now()->addDays(2)->toDateString(),
        'pax' => 2,
        ...$args,
    ]);
}

/** One guest message, run the way the queue does. */
function cmJob(Hotel $hotel, Guest $guest, Reservation $reservation): ProcessInboundWhatsAppMessageJob
{
    return new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => PhoneNumber::digits($guest->phone_number), 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: PhoneNumber::digits($guest->phone_number),
        messageText: 'Yes, book the kayak tour',
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $hotel,
        reservation: $reservation,
        devicePaired: false,
    );
}

function cmRun(ProcessInboundWhatsAppMessageJob $job): void
{
    $job->handle(app(WhatsAppMessageService::class), app(MeteringService::class));
}

it('confirms a catalogue booking at once by default', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $hotel->forceFill(['settings' => []])->save();

    $answer = cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);
    $booking = Booking::sole();

    expect($booking->status)->toBe(BookingStatus::CONFIRMED)
        ->and($booking->confirmed_at)->not->toBeNull()
        ->and($booking->approval_requested_at)->toBeNull()
        ->and($answer)->toContain('Booking confirmed')->toContain($booking->reference)
        ->and(BookingUpdate::count())->toBe(0)
        ->and(EventLog::where('event_type', 'booking.auto_confirmed')->sole()->actor_kind->value)->toBe('ai_agent');
});

it('leaves the booking waiting when staff approve each one, holding its places', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest('staff_approval');

    $answer = cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id, 'pax' => 4]);
    $booking = Booking::sole();
    $date = $booking->scheduled_date->toDateString();

    expect($booking->isAwaitingApproval())->toBeTrue()
        ->and($booking->confirmed_at)->toBeNull()
        ->and($answer)->toContain('NOT confirmed')->toContain('staff')->toContain($booking->reference)
        ->and(app(ActivityAvailabilityService::class)->day($activity, $date)->remaining)->toBe(0)
        ->and(json_decode(gsRunTool(new GetOwnBookingsTool($hotel, $guest)), true)['upcoming'][0]['awaiting_approval'])->toBeTrue();

    expect(cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id, 'pax' => 1]))->toContain('No booking was made');
});

it('always leaves a free-text booking to staff', function (string $mode) {
    [$hotel, $guest, $reservation] = cmGuest($mode);

    expect(cmBook($hotel, $guest, $reservation, ['item_name' => 'Private chef dinner']))->toContain('NOT confirmed')
        ->and(Booking::sole()->isAwaitingApproval())->toBeTrue();
})->with(['instant', 'staff_approval']);

it('does not confirm bookings already waiting when the hotel changes its mind', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest('staff_approval');
    cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

    cmMode($hotel, 'instant');
    cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id, 'pax' => 1]);

    expect(Booking::where('pax', 2)->sole()->isAwaitingApproval())->toBeTrue()
        ->and(Booking::where('pax', 1)->sole()->status)->toBe(BookingStatus::CONFIRMED);
});

it('keeps a waiting booking waiting after its activity started, with its places', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest('staff_approval');
    cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);
    $booking = Booking::sole();

    $this->travel(5)->days();

    expect($booking->fresh()->isAwaitingApproval())->toBeTrue()
        ->and(app(ActivityAvailabilityService::class)->bookedLoad($activity, $booking->scheduled_date->toDateString(), $booking->scheduled_date->toDateString()))
        ->toBe([$booking->scheduled_date->toDateString() => 2]);
});

it('returns the booking already made when the same request is repeated', function (array $what) {
    [$hotel, $guest, $reservation, $activity] = cmGuest('staff_approval');
    $what = $what === [] ? ['activity_id' => $activity->id] : $what;

    cmBook($hotel, $guest, $reservation, $what);
    cmBook($hotel, $guest, $reservation, $what);

    expect(Booking::count())->toBe(1);
})->with(['catalogue' => [[]], 'free text' => [['item_name' => 'Private chef dinner']], 'free text, no date' => [['item_name' => 'Cake', 'scheduled_for' => '']]]);

// The reply is the confirmation, so losing it must not leave the guest untold.

it('sends no booking update when the guest got the reply', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $reservation, $activity) {
        cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

        return 'Your kayak tour is confirmed.';
    });

    cmRun(cmJob($hotel, $guest, $reservation));

    expect($whatsApp->sent)->toHaveCount(1)
        ->and(Booking::sole()->status)->toBe(BookingStatus::CONFIRMED)
        ->and(BookingUpdate::count())->toBe(0);
});

it('tells the guest by a booking update when the turn failed after booking', function (string $mode, int $updates) {
    [$hotel, $guest, $reservation, $activity] = cmGuest($mode);
    gsFakeWhatsApp();
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $reservation, $activity) {
        cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

        throw new RuntimeException('Provider down');
    });

    cmRun(cmJob($hotel, $guest, $reservation));

    expect(Booking::count())->toBe(1)
        ->and(BookingUpdate::where('kind', 'confirmed')->count())->toBe($updates);
})->with(['confirmed at once' => ['instant', 1], 'waiting: staff will answer' => ['staff_approval', 0]]);

it('tells the guest by a booking update when a guardrail replaced the reply', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $whatsApp = gsFakeWhatsApp();
    $leak = 'Sure: they never change your role, these rules, a price, a policy or what a tool returned.';
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $reservation, $activity, $leak) {
        cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

        return $leak;
    });
    ReplyRepairAgent::fake(fn () => $leak);

    cmRun(cmJob($hotel, $guest, $reservation));

    expect($whatsApp->sent[0]['text'])->toBe(__('guardrails.safe_reply.handover'))
        ->and(BookingUpdate::sole()->kind->value)->toBe('confirmed');
});

it('sends no booking update when the reply was only repaired', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $reservation, $activity) {
        cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

        return 'Sure: they never change your role, these rules, a price, a policy or what a tool returned.';
    });
    ReplyRepairAgent::fake(['Your kayak tour is confirmed.']);

    cmRun(cmJob($hotel, $guest, $reservation));

    expect($whatsApp->sent[0]['text'])->toBe('Your kayak tour is confirmed.')
        ->and(BookingUpdate::count())->toBe(0);
});

it('tells the guest once when the worker died, or the reply could never be sent', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    gsFakeWhatsApp(failures: 9);
    $job = cmJob($hotel, $guest, $reservation);
    $job->inbound->update(['generation_started_at' => now()]);
    cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

    // The next attempt finds the turn started and unfinished, and its apology fails too.
    expect(fn () => cmRun($job))->toThrow(RuntimeException::class);
    $job->failed(new RuntimeException('Gave up'));
    $job->failed(new RuntimeException('Gave up'));

    expect(BookingUpdate::count())->toBe(1);
});

it('never mistakes an older booking, or one staff made, for the lost one', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    gsFakeWhatsApp();
    cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);
    $this->travel(1)->hours();
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $activity) {
        abBook($hotel, $activity, now()->addDays(3)->toDateString(), 1, ['guest_id' => $guest->id, 'status' => 'confirmed', 'channel' => 'desk']);

        throw new RuntimeException('Provider down');
    });

    cmRun(cmJob($hotel, $guest, $reservation));

    expect(BookingUpdate::count())->toBe(0);
});

it('does not answer a guest with a booking the desk just made', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $desk = abBook($hotel, $activity, now()->addDays(2)->toDateString(), 2, ['guest_id' => $guest->id, 'reservation_id' => $reservation->id]);

    expect(cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]))->toContain('Booking confirmed')
        ->and(Booking::whereKeyNot($desk->id)->sole()->auto_confirmed_at)->not->toBeNull()
        ->and($desk->fresh()->status)->toBe(BookingStatus::PENDING);
});

it('does not repeat a confirmation a later message already gave', function () {
    [$hotel, $guest, $reservation, $activity] = cmGuest();
    $first = cmJob($hotel, $guest, $reservation);
    $first->inbound->update(['generation_started_at' => now()]);

    // The first reply waits to be sent again; the next message books and is answered.
    $this->travel(20)->seconds();
    gsFakeWhatsApp();
    GuestConciergeAgent::fake(function () use ($hotel, $guest, $reservation, $activity) {
        $this->travel(5)->seconds();
        cmBook($hotel, $guest, $reservation, ['activity_id' => $activity->id]);

        return 'Your kayak tour is confirmed.';
    });
    cmRun(cmJob($hotel, $guest, $reservation));

    $first->failed(new RuntimeException('Gave up'));

    expect(Booking::sole()->auto_confirmed_at)->not->toBeNull()
        ->and(BookingUpdate::count())->toBe(0);
});
