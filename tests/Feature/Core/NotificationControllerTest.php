<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\CreditThresholdNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, FR-024a: each user's own in-app notifications.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function ncNotify(User $user, int $threshold = 80): void
{
    $user->notifyNow(new CreditThresholdNotification($threshold, 10, (string) $user->hotel_group_id), ['database']);
}

it('lists the caller\'s own notifications, newest first, with an unread count', function () {
    [$owner] = blAccount();
    [$other] = blAccount();
    ncNotify($owner, 80);
    $this->travel(1)->minutes();
    ncNotify($owner, 100);
    ncNotify($other);

    $body = blCall($owner, 'GET', '/api/notifications')->assertOk()->json('body');

    expect($body['data'])->toHaveCount(2)
        ->and($body['data'][0]['data']['threshold'])->toBe(100)
        ->and($body['data'][0]['type'])->toBe('credits.threshold')
        ->and($body['data'][0]['title'])->toBe(__('billing.credits_threshold_100_title'))
        ->and($body['meta']['unread_count'])->toBe(2);

    blCall($owner, 'GET', '/api/notifications?per_page=10000')->assertStatus(422);
});

it('never finds another user\'s notification', function () {
    [$owner] = blAccount();
    [$other] = blAccount();
    ncNotify($other);

    blCall($owner, 'POST', '/api/notifications/'.$other->notifications()->first()->id.'/read')->assertNotFound();

    ncNotify($owner);
    $mine = $owner->notifications()->first();

    blCall($owner, 'POST', "/api/notifications/{$mine->id}/read")->assertOk()->assertJsonPath('body.read_at', fn ($at) => $at !== null);
    blCall($owner, 'GET', '/api/notifications?unread=1')->assertOk()->assertJsonCount(0, 'body.data');
});

it('marks only the caller\'s own notifications read', function () {
    [$owner] = blAccount();
    [$other] = blAccount();
    ncNotify($owner);
    ncNotify($owner, 100);
    ncNotify($other);

    blCall($owner, 'POST', '/api/notifications/read-all')->assertOk();

    expect($owner->unreadNotifications()->count())->toBe(0)
        ->and($other->unreadNotifications()->count())->toBe(1);
});

it('refuses marking read during an impersonation session', function () {
    [$owner] = blAccount();
    ncNotify($owner);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $token = impersonationTokenFor($this, $superAdmin, $owner);
    app('auth')->forgetGuards();

    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->getJson('/api/notifications')->assertOk();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->postJson('/api/notifications/read-all')->assertForbidden();

    expect($owner->unreadNotifications()->count())->toBe(1);
});
