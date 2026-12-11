<?php

use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Models\Task;
use App\Models\User;
use App\Notifications\GuestEscalatedNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\ThresholdNotification;
use App\Services\Notifications\NotificationChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/*
| Spec 039, FR-031 – FR-033: a user's quiet hours stop notice emails, never
| in-app notices, and never the ones that need someone now (quickstart Q21).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function qhUser(string $start = '22:00', string $end = '07:00'): array
{
    $hotel = avHotel('Africa/Cairo');
    $user = fdEmployee($hotel, [Permission::CONVERSATIONS_VIEW, Permission::TASKS_UPDATE]);
    $user->forceFill(['quiet_hours_start' => $start, 'quiet_hours_end' => $end])->save();

    return [$user->fresh(), $hotel];
}

it('drops the email of an ordinary notice in quiet hours, keeping it in-app', function () {
    [$user, $hotel] = qhUser();
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix lamp', 'created_by' => 'manual', 'status' => 'pending']);

    // 23:00 in Cairo (UTC+2).
    $this->travelTo(Carbon::parse('2026-12-09 21:00:00', 'UTC'));
    expect((new TaskAssignedNotification($task))->via($user))->toBe(['database']);

    // 08:00 in Cairo: email again.
    $this->travelTo(Carbon::parse('2026-12-10 06:00:00', 'UTC'));
    expect((new TaskAssignedNotification($task))->via($user))->toBe(['database', 'mail']);
});

it('still emails what needs someone now', function () {
    [$user, $hotel] = qhUser();
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Guest needs help', 'created_by' => 'ai', 'status' => 'pending']);
    $this->travelTo(Carbon::parse('2026-12-09 21:00:00', 'UTC'));

    expect((new GuestEscalatedNotification($task))->via($user))->toContain('mail')
        ->and(new ThresholdNotification(NotificationKind::AI_CAP_REACHED, $hotel->id, 10, 10)->via($user))->toContain('mail');
});

it('reads a window across midnight, and equal times as none', function () {
    [$user, $hotel] = qhUser('22:00', '07:00');
    $channels = app(NotificationChannels::class);

    expect($channels->inQuietHours($user, $hotel, Carbon::parse('2026-12-09 21:30:00', 'UTC')))->toBeTrue()   // 23:30
        ->and($channels->inQuietHours($user, $hotel, Carbon::parse('2026-12-10 03:00:00', 'UTC')))->toBeTrue()  // 05:00
        ->and($channels->inQuietHours($user, $hotel, Carbon::parse('2026-12-10 10:00:00', 'UTC')))->toBeFalse(); // 12:00

    $user->forceFill(['quiet_hours_start' => '09:00', 'quiet_hours_end' => '09:00'])->save();
    expect($channels->inQuietHours($user->fresh(), $hotel, Carbon::parse('2026-12-10 07:30:00', 'UTC')))->toBeFalse();
});

it('uses the home hotel\'s time for a notice with no hotel', function () {
    [$user] = qhUser();

    expect(app(NotificationChannels::class)->inQuietHours($user, null, Carbon::parse('2026-12-09 21:00:00', 'UTC')))->toBeTrue();
});

it('refuses half a window', function () {
    [$user] = qhUser();

    $this->withHeaders(apiHeaders())->actingAs($user, 'sanctum')
        ->patchJson('/api/settings/me', ['quiet_hours' => ['start' => '22:00']])
        ->assertUnprocessable();

    $this->withHeaders(apiHeaders())->actingAs($user, 'sanctum')
        ->patchJson('/api/settings/me', ['quiet_hours' => null])
        ->assertOk()
        ->assertJsonPath('body.quiet_hours', null);

    expect(User::find($user->id)->quiet_hours_start)->toBeNull();
});
