<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Tools\CreateBookingTool;
use App\Ai\Tools\SaveGuestEmailTool;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| An email address given in chat (spec 048, FR-031 to FR-033). That it never
| identifies the guest is in GuestIdentityServiceTest.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

/** @return array{0: Hotel, 1: Guest, 2: Reservation} */
function seGuest(?string $email = null, bool $emailUpdates = true): array
{
    [, $hotel] = gsHotel();
    $hotel->forceFill(['settings' => ['bookings' => ['guest_email_updates' => $emailUpdates]]])->save();
    $guest = gsGuest($hotel, ['email' => $email]);

    return [$hotel, $guest, gsInHouse($hotel, $guest)];
}

function seBook(Hotel $hotel, Guest $guest, Reservation $reservation): string
{
    return gsRunTool(new CreateBookingTool($hotel, $guest->fresh(), $reservation), [
        'activity_id' => abActivity($hotel)->id, 'scheduled_for' => now()->addDay()->toDateString(), 'pax' => 1,
    ]);
}

it('saves a valid address on the guest, as typed in chat', function () {
    [, $guest] = seGuest();

    expect(gsRunTool(new SaveGuestEmailTool($guest), ['email' => ' Lina@Example.com ']))->toContain('Saved')
        ->and($guest->fresh())->email->toBe('lina@example.com')->email_from_chat->toBeTrue()
        ->and(EventLog::where('event_type', 'guest.updated')->where('subject_id', $guest->id)->latest('id')->first()->actor_kind->value)->toBe('ai_agent');
});

it('saves nothing for an address that is not valid', function (string $email) {
    [, $guest] = seGuest();

    expect(gsRunTool(new SaveGuestEmailTool($guest), ['email' => $email]))->toContain('not a valid email address')
        ->and($guest->fresh()->email)->toBeNull();
})->with(['', 'lina', 'lina@', str_repeat('a', 250).'@example.com']);

it('never replaces an address on file, even from an outdated copy', function () {
    [, $guest] = seGuest();
    $stale = $guest->fresh();
    $guest->update(['email' => 'desk@example.com']);

    expect(gsRunTool(new SaveGuestEmailTool($stale), ['email' => 'chat@example.com']))->toContain('already has an email address')
        ->and($guest->fresh())->email->toBe('desk@example.com')->email_from_chat->toBeFalse();
});

it('does not say whether another guest uses the address', function () {
    [$hotel, $guest] = seGuest();
    gsGuest($hotel, ['email' => 'known@example.com']);

    expect(gsRunTool(new SaveGuestEmailTool($guest), ['email' => 'known@example.com']))->toBe(
        gsRunTool(new SaveGuestEmailTool(seGuest()[1]), ['email' => 'new@example.com']),
    );
});

it('is offered only when an address is missing and would be used', function (?string $email, bool $updates, bool $offered) {
    [$hotel, $guest, $reservation] = seGuest($email, $updates);

    expect(in_array(SaveGuestEmailTool::class, toolClasses((new GuestConciergeAgent($guest, $hotel, $reservation))->tools()), true))->toBe($offered);
})->with([
    'missing' => [null, true, true],
    'on file' => ['desk@example.com', true, false],
    'email updates off' => [null, false, false],
]);

it('suggests asking once in 24 hours, after the booking is made', function () {
    [$hotel, $guest, $reservation] = seGuest();
    $asks = fn () => str_contains(seBook($hotel, $guest, $reservation), 'ask once');

    expect($asks())->toBeTrue()->and($asks())->toBeFalse()
        ->and(Booking::count())->toBe(2);

    $this->travel(25)->hours();
    expect($asks())->toBeTrue();
});

it('does not suggest asking when there is an address or no email is sent', function (?string $email, bool $updates) {
    expect(seBook(...seGuest($email, $updates)))->not->toContain('email');
})->with(['on file' => ['desk@example.com', true], 'email updates off' => [null, false]]);
