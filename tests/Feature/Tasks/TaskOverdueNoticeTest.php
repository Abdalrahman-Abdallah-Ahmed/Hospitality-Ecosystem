<?php

use App\Enums\Permission;
use App\Jobs\NotifyOverdueTasksJob;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskOverdueNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N3 (FR-018): open tasks past their due date, to the assignee at
| once and to tasks.update holders two hours later, each once.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    $this->travelTo('2026-12-06 10:00:00');
    Notification::fake();
});

function toRun(): void
{
    app()->call([new NotifyOverdueTasksJob, 'handle']);
}

/** @return array{0: Hotel, 1: User, 2: User, 3: Task} */
function toOverdue(string $due = '2026-12-06 09:00:00', string $status = 'pending'): array
{
    [$hotel] = fdHotel(1);
    $assignee = fdEmployee($hotel, []);
    $supervisor = fdEmployee($hotel, [Permission::TASKS_UPDATE]);
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix the AC', 'status' => $status, 'assigned_to_user_id' => $assignee->id, 'due_date' => $due]);

    return [$hotel, $assignee, $supervisor, $task];
}

it('tells the assignee once, on both channels', function () {
    [, $assignee, $supervisor] = toOverdue();

    toRun();
    toRun();

    Notification::assertSentToTimes($assignee, TaskOverdueNotification::class, 1);
    Notification::assertSentTo($assignee, TaskOverdueNotification::class, fn ($n, $channels) => $n->stage === 'assignee' && $channels === ['database', 'mail']);
    Notification::assertNotSentTo($supervisor, TaskOverdueNotification::class);
});

it('tells the tasks.update holders once when still open two hours later', function () {
    [$hotel, $assignee, $supervisor] = toOverdue();

    toRun();
    $this->travelTo('2026-12-06 11:15:00');
    toRun();
    toRun();

    Notification::assertSentToTimes($supervisor, TaskOverdueNotification::class, 1);
    Notification::assertSentTo([$supervisor, adminOfHotel($hotel)], TaskOverdueNotification::class, fn ($n) => $n->stage === 'supervisors');
    Notification::assertSentToTimes($assignee, TaskOverdueNotification::class, 1);
});

it('leaves completed, cancelled and undated tasks alone', function () {
    [, $assignee] = toOverdue(status: 'completed');
    [, $cancelled] = toOverdue(status: 'cancelled');
    [$hotel, $undated] = toOverdue();
    Task::where('assigned_to_user_id', $undated->id)->update(['due_date' => null]);

    toRun();

    Notification::assertNotSentTo([$assignee, $cancelled, $undated], TaskOverdueNotification::class);
});

it('can tell again after the due date moves', function () {
    [, $assignee, , $task] = toOverdue();

    toRun();
    $task->update(['due_date' => '2026-12-06 09:30:00']);
    toRun();

    Notification::assertSentToTimes($assignee, TaskOverdueNotification::class, 2);
});

it('keeps each hotel\'s tasks to its own staff', function () {
    [, $assignee] = toOverdue();
    [, , $otherSupervisor] = toOverdue('2026-12-07 09:00:00');
    $this->travelTo('2026-12-06 12:00:00');

    toRun();

    Notification::assertSentTo($assignee, TaskOverdueNotification::class);
    Notification::assertNotSentTo($otherSupervisor, TaskOverdueNotification::class);
});
