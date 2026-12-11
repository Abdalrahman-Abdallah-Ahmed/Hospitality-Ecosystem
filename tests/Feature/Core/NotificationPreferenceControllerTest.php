<?php

use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\NotificationPreference;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskOverdueNotification;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, US5 (FR-013 – FR-016, FR-030): each user chooses which notices
| also email them; mandatory ones always do.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function npKinds(array $body): array
{
    return collect($body)->pluck('kind')->all();
}

it('lists only the kinds the user can receive, with their defaults', function () {
    [$hotel] = fdHotel(1);
    $employee = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $reader = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW, Permission::RESERVATIONS_VIEW]);

    $kinds = npKinds(blCall($employee, 'GET', '/api/notification-preferences')->assertOk()->json('body'));

    expect($kinds)->toContain('task.assigned', 'task.overdue', 'account.access_changed', 'account.support_session')
        ->not->toContain('guest.escalated')
        ->not->toContain('billing.standing');

    $body = collect(blCall($reader, 'GET', '/api/notification-preferences')->json('body'))->keyBy('kind');

    expect($body['guest.escalated'])->toBe(['kind' => 'guest.escalated', 'channels' => ['database', 'mail'], 'email' => true, 'email_default' => true, 'mandatory' => false])
        ->and($body['reservation.whatsapp_created']['email'])->toBeFalse()
        ->and($body['task.completed']['email'])->toBeNull()
        ->and($body['account.support_session']['mandatory'])->toBeTrue();
});

it('shows the email the hotel\'s default gives a user who has not chosen', function () {
    [$hotel] = fdHotel(1);
    $reader = fdEmployee($hotel, [Permission::RESERVATIONS_VIEW]);
    $hotel->forceFill(['settings' => ['notifications' => ['kinds' => ['reservation.whatsapp_created' => ['email_default' => true]]]]])->save();

    $body = collect(blCall($reader, 'GET', '/api/notification-preferences')->assertOk()->json('body'))->keyBy('kind');

    expect($body['reservation.whatsapp_created']['email'])->toBeTrue()
        ->and($body['reservation.whatsapp_created']['email_default'])->toBeTrue();
});

it('shows the owner the billing kinds as mandatory', function () {
    [$owner] = blAccount();

    $body = collect(blCall($owner, 'GET', '/api/notification-preferences')->json('body'))->keyBy('kind');

    expect($body['billing.standing']['mandatory'])->toBeTrue()
        ->and($body['billing.statement']['mandatory'])->toBeFalse()
        ->and($body['billing.statement']['channels'])->toBe(['mail']);
});

it('switches an email off and keeps the inbox copy', function () {
    [$hotel] = fdHotel(1);
    $employee = fdEmployee($hotel, []);

    blCall($employee, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'task.overdue', 'email' => false]]])
        ->assertOk()
        ->assertJsonFragment(['kind' => 'task.overdue', 'email' => false]);

    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix', 'status' => 'pending', 'assigned_to_user_id' => $employee->id]);

    expect((new TaskOverdueNotification($task, 'assignee'))->via($employee->fresh()))->toBe(['database']);

    blCall($employee, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'task.overdue', 'email' => true]]])->assertOk();

    expect(NotificationPreference::where('user_id', $employee->id)->count())->toBe(1)
        ->and((new TaskOverdueNotification($task, 'assignee'))->via($employee->fresh()))->toBe(['database', 'mail']);
});

it('refuses what cannot be changed', function (array $preference) {
    [$owner] = blAccount();
    [$hotel] = fdHotel(1);
    $employee = fdEmployee($hotel, []);

    blCall($owner, 'PUT', '/api/notification-preferences', ['preferences' => [$preference]])->assertStatus(422);
    blCall($employee, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'guest.escalated', 'email' => false]]])->assertStatus(422);
})->with([
    'mandatory' => [['kind' => 'billing.standing', 'email' => false]],
    'unknown kind' => [['kind' => 'nope', 'email' => false]],
    'inbox only' => [['kind' => 'insights.ready', 'email' => true]],
    'no email flag' => [['kind' => 'task.overdue']],
]);

it('refuses an empty or oversized list', function () {
    [$owner] = blAccount();

    blCall($owner, 'PUT', '/api/notification-preferences', ['preferences' => []])->assertStatus(422);
    blCall($owner, 'PUT', '/api/notification-preferences', ['preferences' => array_fill(0, 51, ['kind' => 'task.overdue', 'email' => false])])->assertStatus(422);
});

it('lets a mandatory kind be confirmed on', function () {
    [$owner] = blAccount();

    blCall($owner, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'billing.standing', 'email' => true]]])->assertOk();
});

it('changes only the caller\'s own settings', function () {
    [$hotel] = fdHotel(1);
    $me = fdEmployee($hotel, []);
    $colleague = fdEmployee($hotel, []);

    blCall($me, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'task.assigned', 'email' => false]], 'user_id' => $colleague->id])->assertOk();

    expect($colleague->fresh()->wantsEmail(NotificationKind::TASK_ASSIGNED))->toBeTrue()
        ->and($me->fresh()->wantsEmail(NotificationKind::TASK_ASSIGNED))->toBeFalse();
});

it('works for a read-only account', function () {
    [$owner, $account] = blAccount();
    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);

    blCall($owner, 'PUT', '/api/notification-preferences', ['preferences' => [['kind' => 'task.overdue', 'email' => false]]])->assertOk();
});

it('refuses a support session', function () {
    [$owner] = blAccount();
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $token = impersonationTokenFor($this, $superAdmin, $owner);
    app('auth')->forgetGuards();
    $headers = [...apiHeaders(), 'Authorization' => "Bearer {$token}"];

    $this->withHeaders($headers)->getJson('/api/notification-preferences')->assertOk();
    $this->withHeaders($headers)->putJson('/api/notification-preferences', ['preferences' => [['kind' => 'task.overdue', 'email' => false]]])->assertForbidden();

    expect(NotificationPreference::count())->toBe(0);
});
