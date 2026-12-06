<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\CreditThresholdNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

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

/*
| Spec 037: kind, hotel and link on each item; hotel and kind filters; the
| notices of a hotel the user no longer reaches are hidden.
*/

function ncStore(User $user, string $type, ?string $hotelId, array $extra = []): string
{
    return $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => $type,
        'data' => ['title' => 'T', 'body' => 'B', 'hotel_id' => $hotelId, 'link' => $hotelId ? ['resource' => 'tasks', 'id' => 'x'] : null, ...$extra],
    ])->id;
}

it('gives each item its kind, hotel and link, kept out of data', function () {
    [$owner, , $hotels] = blAccount();
    ncStore($owner, 'task.assigned', $hotels[0]->id, ['due' => 'soon']);

    $item = blCall($owner, 'GET', '/api/notifications')->assertOk()->json('body.data.0');

    expect($item['kind'])->toBe('task.assigned')
        ->and($item['hotel_id'])->toBe($hotels[0]->id)
        ->and($item['link'])->toEqual(['resource' => 'tasks', 'id' => 'x'])
        ->and($item['data'])->toBe(['due' => 'soon']);
});

it('filters by kind, matching every stored type of a billing kind', function () {
    [$owner, , $hotels] = blAccount();
    ncStore($owner, 'billing.grace_started', null);
    ncStore($owner, 'billing.payment_received', null);
    ncStore($owner, 'task.assigned', $hotels[0]->id);

    $body = blCall($owner, 'GET', '/api/notifications?kind=billing.standing')->assertOk()->json('body');

    expect($body['data'])->toHaveCount(1)
        ->and($body['data'][0]['type'])->toBe('billing.grace_started')
        ->and($body['data'][0]['kind'])->toBe('billing.standing')
        ->and($body['meta']['unread_count'])->toBe(1);

    blCall($owner, 'GET', '/api/notifications?kind=nope')->assertStatus(422);
});

it('filters by hotel and hides hotels the user no longer reaches', function () {
    [$owner, , $hotels] = blAccount([1, 1]);
    $employee = fdEmployee($hotels[0], []);
    $employee->hotels()->attach($hotels[1]->id, ['id' => (string) Str::uuid(), 'role' => 'employee']);
    ncStore($employee, 'task.assigned', $hotels[0]->id);
    ncStore($employee, 'task.assigned', $hotels[1]->id);
    ncStore($employee, 'account.access_changed', null);

    blCall($employee, 'GET', '/api/notifications?hotel_id='.$hotels[1]->id)->assertOk()->assertJsonCount(1, 'body.data');

    $employee->hotels()->detach($hotels[1]->id);
    $body = blCall($employee->fresh(), 'GET', '/api/notifications')->assertOk()->json('body');

    expect(collect($body['data'])->pluck('hotel_id')->all())->not->toContain($hotels[1]->id)
        ->and($body['data'])->toHaveCount(2)
        ->and($body['meta']['unread_count'])->toBe(2);
    blCall($employee->fresh(), 'GET', '/api/notifications?hotel_id='.$hotels[1]->id)->assertOk()->assertJsonCount(0, 'body.data');
});

it('marks read only the filtered hotel\'s notices', function () {
    [$owner, , $hotels] = blAccount([1, 1]);
    ncStore($owner, 'task.assigned', $hotels[0]->id);
    ncStore($owner, 'task.assigned', $hotels[1]->id);

    blCall($owner, 'POST', '/api/notifications/read-all?hotel_id='.$hotels[0]->id)->assertOk();

    expect($owner->unreadNotifications()->get()->pluck('data.hotel_id')->all())->toBe([$hotels[1]->id]);
});
