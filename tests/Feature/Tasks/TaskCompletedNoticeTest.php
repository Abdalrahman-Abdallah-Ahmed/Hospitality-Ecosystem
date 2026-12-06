<?php

use App\Enums\HousekeepingKind;
use App\Enums\Permission;
use App\Models\Task;
use App\Notifications\TaskCompletedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N14: the creator of a task hears when someone else completes it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('tells the creator in the inbox when someone else completes their task', function () {
    [$hotel] = fdHotel(1);
    $creator = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $worker = fdEmployee($hotel, [Permission::TASKS_VIEW, Permission::TASKS_UPDATE]);
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix the AC', 'status' => 'pending', 'created_by_user_id' => $creator->id, 'assigned_to_user_id' => $worker->id]);

    hkSetTaskStatus($this, $worker, $task, 'completed')->assertOk();

    Notification::assertSentTo($creator, TaskCompletedNotification::class, function (TaskCompletedNotification $n, array $channels) use ($creator, $worker) {
        return $channels === ['database'] && str_contains($n->toArray($creator)['body'], $worker->name);
    });
    Notification::assertNotSentTo($worker, TaskCompletedNotification::class);
});

it('tells nobody when the creator completes it, or nobody created it', function () {
    [$hotel] = fdHotel(1);
    $creator = fdEmployee($hotel, [Permission::TASKS_VIEW, Permission::TASKS_UPDATE]);
    $mine = Task::create(['hotel_id' => $hotel->id, 'title' => 'Mine', 'status' => 'pending', 'created_by_user_id' => $creator->id]);
    $system = Task::create(['hotel_id' => $hotel->id, 'title' => 'System', 'status' => 'pending']);

    hkSetTaskStatus($this, $creator, $mine, 'completed')->assertOk();
    hkSetTaskStatus($this, $creator, $system, 'completed')->assertOk();

    Notification::assertNotSentTo($creator, TaskCompletedNotification::class);
});

it('tells the creator when an inspection is recorded through the housekeeping endpoint', function () {
    [$hotel, , [$room]] = fdHotel(1);
    $creator = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $inspection = Task::create(['hotel_id' => $hotel->id, 'title' => 'Inspect the room', 'status' => 'pending', 'room_id' => $room->id, 'created_by_user_id' => $creator->id]);
    $inspection->forceFill(['housekeeping_kind' => HousekeepingKind::INSPECTION])->save();

    fdPost($this, adminOfHotel($hotel), "/api/task/{$inspection->id}/inspection", ['result' => 'pass'])->assertOk();

    Notification::assertSentToTimes($creator, TaskCompletedNotification::class, 1);
});
