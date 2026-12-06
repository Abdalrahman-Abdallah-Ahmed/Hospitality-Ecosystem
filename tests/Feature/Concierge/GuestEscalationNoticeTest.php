<?php

use App\Ai\Tools\EscalateToHumanTool;
use App\Enums\Permission;
use App\Models\User;
use App\Notifications\AiTaskCreatedNotification;
use App\Notifications\GuestEscalatedNotification;
use App\Notifications\GuestMemoryRequestNotification;
use App\Notifications\PlatformAlertNotification;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, US2 (N1, N2): a guest who needs a person reaches the staff who may
| read their conversation, once per escalation.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('tells conversations.view holders in the inbox and by email, and nobody else', function () {
    [$admin, $hotel] = gsHotel();
    $guest = gsGuest($hotel, ['first_name' => 'Sara', 'last_name' => 'Ali']);
    $reader = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW]);
    $other = fdEmployee($hotel, [Permission::TASKS_UPDATE]);
    [, $otherHotel] = gsHotel();
    $elsewhere = fdEmployee($otherHotel, [Permission::CONVERSATIONS_VIEW]);

    gsRunTool(new EscalateToHumanTool($guest, $hotel, gsInHouse($hotel, $guest)), ['reason' => 'My card was charged twice']);

    Notification::assertSentTo([User::find($admin->id), $reader], GuestEscalatedNotification::class, function (GuestEscalatedNotification $n, array $channels) use ($reader) {
        $body = $n->toArray($reader)['body'];

        return $channels === ['database', 'mail']
            && str_contains($body, 'Sara Ali')
            && ! str_contains($body, 'charged twice');
    });
    Notification::assertNotSentTo($other, GuestEscalatedNotification::class);
    Notification::assertNotSentTo($elsewhere, GuestEscalatedNotification::class);
    Notification::assertNotSentTo([User::find($admin->id), $reader], AiTaskCreatedNotification::class);
});

it('sends nothing more when the guest asks again', function () {
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel);
    $reader = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW]);
    $reservation = gsInHouse($hotel, $guest);

    gsRunTool(new EscalateToHumanTool($guest, $hotel, $reservation), ['reason' => 'Room too cold']);
    gsRunTool(new EscalateToHumanTool($guest, $hotel, $reservation), ['reason' => 'Still nobody came']);

    Notification::assertSentToTimes($reader, GuestEscalatedNotification::class, 1);
});

it('sends a memory request to guest_memories.delete holders instead', function () {
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel, ['first_name' => 'Sara']);
    $reader = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW]);
    $keeper = fdEmployee($hotel, [Permission::GUEST_MEMORIES_DELETE]);

    gsRunTool(new EscalateToHumanTool($guest, $hotel, gsInHouse($hotel, $guest)), [
        'reason' => 'Asked us to forget their allergy',
        'request_type' => 'forget_memory',
    ]);

    Notification::assertSentTo($keeper, GuestMemoryRequestNotification::class, function (GuestMemoryRequestNotification $n) use ($keeper, $guest) {
        $stored = $n->toArray($keeper);

        return $n->databaseType($keeper) === 'guest.memory_request'
            && $stored['link'] === ['resource' => 'guests', 'id' => $guest->id]
            && ! str_contains($stored['body'], 'allergy');
    });
    Notification::assertNotSentTo($reader, GuestMemoryRequestNotification::class);
    Notification::assertNotSentTo($keeper, GuestEscalatedNotification::class);
});

/*
| Spec 037, N5: the shared WhatsApp number's credentials refused. Every hotel
| uses the one platform number, so this is a platform alert, not a hotel notice.
*/

function genWhatsAppAnswers(int $status, array $body): void
{
    config(['ops.alert_email' => 'ops@example.test']);
    Http::fake(['graph.facebook.com/*' => Http::response($body, $status)]);
}

function genSend(): void
{
    try {
        app(WhatsAppMessageService::class)->send('201001234567', 'Your room is ready');
    } catch (RuntimeException) {
        // The send still fails as before; the alert rides along.
    }
}

it('alerts the platform once an hour when the credentials are refused, and no hotel user', function () {
    [$admin] = gsHotel();
    genWhatsAppAnswers(401, ['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']]);

    genSend();
    genSend();

    $alerts = Notification::sent(new AnonymousNotifiable, PlatformAlertNotification::class);
    expect($alerts)->toHaveCount(1)
        ->and(implode(' ', $alerts->first()->lines))->not->toContain('201001234567')
        ->and(implode(' ', $alerts->first()->lines))->not->toContain('room is ready');
    Notification::assertNothingSentTo(User::find($admin->id));

    $this->travel(61)->minutes();
    genSend();

    expect(Notification::sent(new AnonymousNotifiable, PlatformAlertNotification::class))->toHaveCount(2);
});

it('raises no alert when one guest number is refused', function () {
    genWhatsAppAnswers(400, ['error' => ['code' => 131026, 'message' => 'Message undeliverable']]);

    genSend();

    expect(Notification::sent(new AnonymousNotifiable, PlatformAlertNotification::class))->toHaveCount(0);
});
