<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\NotificationPreference;
use App\Models\StaffRole;
use App\Models\User;
use App\Notifications\AccessChangedNotification;
use App\Notifications\AdminChangedNotification;
use App\Notifications\SupportSessionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037: notices about a user's own access (N15) and the account's admins
| (N7), and about support sessions (N17).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('tells an employee, not the admin, that their staff role changed', function () {
    [$owner, , [$hotel]] = blAccount();
    $employee = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $role = StaffRole::create(['hotel_id' => $hotel->id, 'name' => 'Front desk', 'permissions' => [Permission::RESERVATIONS_VIEW->value]]);

    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['staff_role_id' => $role->id])->assertOk();

    Notification::assertSentTo($employee, AccessChangedNotification::class, function (AccessChangedNotification $n, array $channels) use ($employee) {
        return $channels === ['database'] && str_contains($n->toArray($employee)['body'], 'Front desk');
    });
    Notification::assertNotSentTo($owner, AccessChangedNotification::class);
});

it('tells each employee of a role when its permissions change, and nobody on a rename', function () {
    [$owner, , [$hotel]] = blAccount();
    $first = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $second = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'staff_role_id' => $first->staff_role_id]);
    $roleId = $first->staff_role_id;

    blCall($owner, 'PUT', "/api/staff-roles/{$roleId}", ['name' => 'Renamed'])->assertOk();
    Notification::assertNothingSent();

    blCall($owner, 'PUT', "/api/staff-roles/{$roleId}", ['permissions' => [Permission::TASKS_VIEW->value, Permission::TASKS_UPDATE->value]])->assertOk();

    Notification::assertSentTo([$first, $second], AccessChangedNotification::class, fn ($n) => $n->change === 'permissions');
});

it('tells the owner and the user when the owner makes someone an admin, and when they stop being one', function () {
    [$owner, , [$hotel]] = blAccount();
    $employee = fdEmployee($hotel, []);

    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['role' => 'admin'])->assertOk();

    Notification::assertSentTo([$owner, $employee], AdminChangedNotification::class,
        fn ($n, $channels) => $n->change === 'promoted' && $channels === ['database', 'mail']);

    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['role' => 'employee'])->assertOk();

    Notification::assertSentTo([$owner, $employee], AdminChangedNotification::class, fn ($n) => $n->change === 'demoted');
});

it('tells the owner when an admin is removed', function () {
    [$owner, , [$hotel]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);

    blCall($owner, 'DELETE', "/api/users/{$admin->id}")->assertOk();

    Notification::assertSentTo($owner, AdminChangedNotification::class, fn ($n) => $n->change === 'removed' && $n->userName === $admin->name);
});

it('tells the owner and the user when a super admin changes the owner role', function () {
    [$owner, , [$hotel]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')
        ->putJson("/api/superadmin/users/{$owner->id}/access", ['group_role' => null])->assertOk();

    Notification::assertSentTo($owner, AdminChangedNotification::class, fn ($n) => $n->change === 'owner_changed');
    Notification::assertNotSentTo($admin, AdminChangedNotification::class);
});

it('emails the user, and only by email, when a support session starts', function () {
    [$owner] = blAccount();
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    impersonationTokenFor($this, $superAdmin, $owner);

    Notification::assertSentTo($owner, SupportSessionNotification::class, function (SupportSessionNotification $n, array $channels) use ($owner, $superAdmin) {
        return $channels === ['mail']
            && ! str_contains($n->toMail($owner)->render(), $superAdmin->email);
    });
});

it('ignores a preference that would switch off a mandatory email', function () {
    [$owner] = blAccount();
    NotificationPreference::create(['user_id' => $owner->id, 'kind' => 'account.admin_changed', 'email' => false]);

    expect((new AdminChangedNotification('x', 'Sara', 'promoted'))->via($owner->fresh()))->toBe(['database', 'mail']);
});

it('tells an employee again when they are moved back to a role they had before', function () {
    [$owner, , [$hotel]] = blAccount();
    $employee = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $first = $employee->staff_role_id;
    $second = StaffRole::create(['hotel_id' => $hotel->id, 'name' => 'Front desk', 'permissions' => [Permission::RESERVATIONS_VIEW->value]]);

    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['staff_role_id' => $second->id])->assertOk();
    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['staff_role_id' => $first])->assertOk();
    blCall($owner, 'PUT', "/api/users/{$employee->id}", ['staff_role_id' => $second->id])->assertOk();

    Notification::assertSentToTimes($employee, AccessChangedNotification::class, 3);
});
