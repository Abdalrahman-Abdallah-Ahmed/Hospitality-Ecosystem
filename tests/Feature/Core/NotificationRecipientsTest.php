<?php

use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Notifications\NotificationReceipts;
use App\Services\Notifications\NotificationRecipients;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
| Spec 037, FR-001 – FR-006, FR-011: who receives a staff notice, and only once.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function nrIds($users): array
{
    return collect($users)->map->getKey()->sort()->values()->all();
}

function nrRecipients(): NotificationRecipients
{
    return app(NotificationRecipients::class);
}

it('picks the users of the hotel who hold the permission, admins included', function () {
    [$owner, , $hotels] = blAccount([1, 1]);
    $with = fdEmployee($hotels[0], [Permission::BOOKINGS_UPDATE_STATUS]);
    $without = fdEmployee($hotels[0], [Permission::BOOKINGS_VIEW]);
    $otherHotel = fdEmployee($hotels[1], [Permission::BOOKINGS_UPDATE_STATUS]);
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotels[0]->id]);

    $users = nrRecipients()->holding(Permission::BOOKINGS_UPDATE_STATUS, $hotels[0]->id);

    expect(nrIds($users))->toBe(nrIds([$owner, $with, $admin]))
        ->and(nrIds($users))->not->toContain($without->id)
        ->and(nrIds($users))->not->toContain($otherHotel->id);
});

it('gives an employee with no role the employee defaults', function () {
    [, , $hotels] = blAccount();
    $roleless = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotels[0]->id]);
    $default = Permission::employeeDefaults()[0];

    expect(nrIds(nrRecipients()->holding($default, $hotels[0]->id)))->toContain($roleless->id);
});

it('counts an admin who reaches the hotel through a membership, whatever hotel they last chose', function () {
    [, , $hotels] = blAccount([1, 1]);
    [, , $otherHotels] = blAccount();
    $member = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $otherHotels[0]->id]);
    $member->hotels()->attach($hotels[1]->id, ['id' => (string) Str::uuid(), 'role' => 'admin']);

    // Working in their home hotel does not narrow who receives another hotel's notice.
    TenantContext::runForHotel($otherHotels[0]->id, function () use ($hotels, $member) {
        expect(nrIds(nrRecipients()->holding(Permission::TASKS_UPDATE, $hotels[1]->id)))->toContain($member->id);
    });
});

it('reads an employee\'s own role while a request works in another hotel', function () {
    [, , $hotels] = blAccount([1, 1]);
    $employee = fdEmployee($hotels[0], [Permission::TASKS_UPDATE]);
    $employee->hotels()->attach($hotels[1]->id, ['id' => (string) Str::uuid(), 'role' => 'employee']);

    TenantContext::runForHotel($hotels[1]->id, function () use ($hotels, $employee) {
        expect(nrIds(nrRecipients()->holding(Permission::TASKS_UPDATE, $hotels[1]->id)))->toContain($employee->id);
    });
});

it('leaves out super admins, suspended users and the actor', function () {
    [$owner, $account, $hotels] = blAccount();
    $actor = fdEmployee($hotels[0], [Permission::TASKS_UPDATE]);
    User::factory()->role(UserRole::SUPER_ADMIN)->create(['hotel_id' => $hotels[0]->id]);

    expect(nrIds(nrRecipients()->holding(Permission::TASKS_UPDATE, $hotels[0]->id, $actor)))->toBe([$owner->id]);

    $account->forceFill(['suspended_at' => now()])->save();

    expect(nrRecipients()->holding(Permission::TASKS_UPDATE, $hotels[0]->id))->toBeEmpty();
});

it('falls back to the admins, then the owner, and logs it', function () {
    [$owner, , $hotels] = blAccount();
    Log::spy();

    $users = nrRecipients()->forKind(NotificationKind::GUEST_ESCALATED, $hotels[0]->id);

    // The owner is an admin of the hotel: the admins fallback.
    expect(nrIds($users))->toBe([$owner->id]);

    $users = nrRecipients()->forKind(NotificationKind::GUEST_ESCALATED, $hotels[0]->id, $owner);

    expect($users)->toBeEmpty();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['kind'] === 'guest.escalated' && $context['fallback'] === 'none');
});

it('sends to permission holders without falling back', function () {
    [$owner, , $hotels] = blAccount();
    $holder = fdEmployee($hotels[0], [Permission::CONVERSATIONS_VIEW]);
    Log::spy();

    expect(nrIds(nrRecipients()->forKind(NotificationKind::GUEST_ESCALATED, $hotels[0]->id)))->toBe(nrIds([$owner, $holder]));
    Log::shouldNotHaveReceived('warning');
});

it('keeps a named person only while they reach the hotel', function () {
    [, , $hotels] = blAccount([1, 1]);
    [, , $elsewhere] = blAccount();
    $uploader = fdEmployee($hotels[0], []);
    $stranger = fdEmployee($elsewhere[0], []);

    expect(nrIds(nrRecipients()->person($uploader, $hotels[0]->id)))->toBe([$uploader->id])
        ->and(nrRecipients()->person($stranger, $hotels[0]->id))->toBeEmpty()
        ->and(nrRecipients()->person($uploader, $hotels[0]->id, $uploader))->toBeEmpty()
        ->and(nrRecipients()->person(null, $hotels[0]->id))->toBeEmpty();
});

it('rechecks the permission and the hotel at delivery', function () {
    [, , $hotels] = blAccount();
    $employee = fdEmployee($hotels[0], [Permission::CONVERSATIONS_VIEW]);

    expect(nrRecipients()->stillEligible($employee, NotificationKind::GUEST_ESCALATED, $hotels[0]->id))->toBeTrue();

    StaffRole::withoutGlobalScope('hotel')->find($employee->staff_role_id)->update(['permissions' => []]);

    expect(nrRecipients()->stillEligible($employee->fresh(), NotificationKind::GUEST_ESCALATED, $hotels[0]->id))->toBeFalse();
    // A named person needs only the hotel.
    expect(nrRecipients()->stillEligible($employee->fresh(), NotificationKind::TASK_ASSIGNED, $hotels[0]->id))->toBeTrue();

    [, , $other] = blAccount();
    expect(nrRecipients()->stillEligible($employee->fresh(), NotificationKind::TASK_ASSIGNED, $other[0]->id))->toBeFalse();
});

it('claims each user once per event', function () {
    [$owner, , $hotels] = blAccount();
    $employee = fdEmployee($hotels[0], []);
    $receipts = app(NotificationReceipts::class);

    expect(nrIds($receipts->claim(NotificationKind::TASK_ASSIGNED, 'task:1', [$owner, $employee, $owner])))->toBe(nrIds([$owner, $employee]))
        ->and($receipts->claim(NotificationKind::TASK_ASSIGNED, 'task:1', [$owner, $employee]))->toBeEmpty()
        ->and(nrIds($receipts->claim(NotificationKind::TASK_ASSIGNED, 'task:2', [$owner])))->toBe([$owner->id])
        ->and(nrIds($receipts->claim(NotificationKind::TASK_OVERDUE, 'task:1', [$owner])))->toBe([$owner->id]);
});

it('never picks another hotel\'s staff for any permission-based kind', function () {
    [, , [$hotelA]] = blAccount();
    [$ownerB, , [$hotelB]] = blAccount();
    $everything = fdEmployee($hotelB, Permission::cases());

    foreach (NotificationKind::cases() as $kind) {
        if ($kind->permission() === null) {
            continue;
        }

        expect(nrIds(nrRecipients()->forKind($kind, $hotelA->id)))
            ->not->toContain($everything->id)
            ->not->toContain($ownerB->id);
    }
});
