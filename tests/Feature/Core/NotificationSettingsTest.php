<?php

use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Models\NotificationPreference;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskCompletedNotification;
use App\Services\Notifications\NotificationChannels;
use App\Support\Settings\HotelSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

/*
| Spec 039, User Story 3: which notices a hotel uses and its email defaults
| (FR-025 – FR-030; quickstart Q18 – Q20, Q22).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @param array<string, array<string, bool>> $kinds */
function nsKinds(User $user, array $kinds, ?string $level = 'hotel'): TestResponse
{
    return test()->withHeaders(apiHeaders())->actingAs($user, 'sanctum')
        ->patchJson("/api/settings/{$level}/notifications", ['values' => ['kinds' => $kinds]]);
}

it('stops a notice kind a hotel turned off, there only', function () {
    $hotel = avHotel();
    $other = avHotel();
    $admin = adminOfHotel($hotel);

    nsKinds($admin, ['task.completed' => ['enabled' => false]])->assertOk();

    expect(HotelSettings::for($hotel->fresh())->kindEnabled(NotificationKind::TASK_COMPLETED))->toBeFalse()
        ->and(HotelSettings::for($other->fresh())->kindEnabled(NotificationKind::TASK_COMPLETED))->toBeTrue();

    // The delivery-time check drops it on every channel.
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix lamp', 'created_by' => 'manual', 'status' => 'pending']);
    $notice = new TaskCompletedNotification($task, $admin->name);
    expect($notice->shouldSend($admin, 'database'))->toBeFalse();
});

it('never turns off a mandatory notice, nor its email', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);

    nsKinds($admin, ['guest.escalated' => ['enabled' => true], 'billing.standing' => ['enabled' => false]])->assertUnprocessable();
    nsKinds($admin, ['task.assigned' => ['colour' => true]])->assertUnprocessable();
    nsKinds($admin, ['task.completed' => ['email_default' => true]])->assertUnprocessable(); // never emailed

    expect(HotelSettings::for($hotel->fresh())->kindEnabled(NotificationKind::BILLING_STANDING))->toBeTrue();
});

it('emails by the user\'s choice, else the hotel\'s default, else the platform\'s', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $user = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW]);
    $channels = app(NotificationChannels::class);

    expect($channels->email($user, NotificationKind::GUEST_ESCALATED, $hotel->fresh()))->toBeTrue();

    nsKinds($admin, ['guest.escalated' => ['email_default' => false]])->assertOk();
    expect($channels->email($user->fresh(), NotificationKind::GUEST_ESCALATED, $hotel->fresh()))->toBeFalse();

    NotificationPreference::create(['user_id' => $user->id, 'kind' => NotificationKind::GUEST_ESCALATED, 'email' => true]);
    expect($channels->email($user->fresh(), NotificationKind::GUEST_ESCALATED, $hotel->fresh()))->toBeTrue();
});

it('lets a hotel inherit the account\'s notice settings and override them', function () {
    [$owner, $hotel] = hsOwner('Notices Hotel');

    nsKinds($owner, ['task.completed' => ['enabled' => false]], 'account')->assertOk();

    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')->getJson('/api/settings/hotel/notifications')
        ->assertOk()
        ->assertJson(fn ($json) => $json->has('body.kinds')->etc());

    expect(HotelSettings::for($hotel->fresh())->kindSetting(NotificationKind::TASK_COMPLETED, 'enabled'))
        ->toBe(['value' => false, 'source' => 'account']);

    nsKinds($owner, ['task.completed' => ['enabled' => true]])->assertOk();
    expect(HotelSettings::for($hotel->fresh())->kindEnabled(NotificationKind::TASK_COMPLETED))->toBeTrue();

    // Resetting the hotel's choice of a dotted kind follows the account again.
    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/hotel/notifications', ['reset' => ['kinds.task.completed']])->assertOk();
    expect(HotelSettings::for($hotel->fresh())->kindEnabled(NotificationKind::TASK_COMPLETED))->toBeFalse();
});

it('keeps the hotel section from employees without the permission, not their own settings', function () {
    $hotel = avHotel();
    $employee = fdEmployee($hotel, [Permission::NOTIFICATION_SETTINGS_VIEW]);

    nsKinds($employee, ['task.completed' => ['enabled' => false]])->assertForbidden();

    $this->withHeaders(apiHeaders())->actingAs($employee, 'sanctum')
        ->patchJson('/api/settings/me', ['quiet_hours' => ['start' => '22:00', 'end' => '07:00']])
        ->assertOk()
        ->assertJsonPath('body.quiet_hours', ['start' => '22:00', 'end' => '07:00']);
});

it('lists the six settings groups for the role editor', function () {
    $hotel = avHotel();

    $groups = collect($this->withHeaders(apiHeaders())->actingAs(adminOfHotel($hotel), 'sanctum')
        ->getJson('/api/permissions')->assertOk()->json('body'))->flatten()->implode(' ');

    foreach (['general_settings', 'operations_settings', 'ai_concierge_settings', 'invoice_settings', 'voucher_settings', 'notification_settings'] as $group) {
        expect($groups)->toContain($group);
    }
});
