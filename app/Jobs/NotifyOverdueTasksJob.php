<?php

namespace App\Jobs;

use App\Enums\NotificationKind;
use App\Enums\QueueLane;
use App\Enums\TaskStatus;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskOverdueNotification;
use App\Services\CreationNotificationService;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Tells staff about open tasks past their due date (spec 037, N3, FR-018):
 * the assignees as soon as a run sees it, the holders of tasks.update once it
 * is still open two hours later.
 *
 * Runs every 15 minutes. A receipt per task, due date and stage makes each
 * notice go out once, whatever the number of runs; a new due date starts
 * over. Tasks overdue for more than a week are left alone: whoever needed to
 * hear about them already has.
 */
class NotifyOverdueTasksJob implements ShouldQueue
{
    use Queueable;

    public const SUPERVISOR_DELAY_HOURS = 2;

    private const LOOKBACK_DAYS = 7;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(CreationNotificationService $tasks, NotificationRecipients $recipients, StaffNotices $notices): void
    {
        Hotel::query()
            ->where('is_active', true)
            ->notSuspended()
            ->orderBy('id')
            ->chunkById(100, function ($hotels) use ($tasks, $recipients, $notices): void {
                foreach ($hotels as $hotel) {
                    try {
                        TenantContext::runForHotel($hotel->id, fn () => $this->notifyHotel($hotel, $tasks, $recipients, $notices));
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    private function notifyHotel(Hotel $hotel, CreationNotificationService $tasks, NotificationRecipients $recipients, StaffNotices $notices): void
    {
        $supervisorsAfter = now()->subHours(self::SUPERVISOR_DELAY_HOURS);
        // The same for every task of the hotel; looked up once a task needs it.
        $supervisors = null;

        Task::query()
            ->whereIn('status', [TaskStatus::PENDING, TaskStatus::IN_PROGRESS])
            ->whereBetween('due_date', [now()->subDays(self::LOOKBACK_DAYS), now()])
            ->orderBy('id')
            ->chunkById(200, function ($overdue) use ($hotel, $tasks, $recipients, $notices, $supervisorsAfter, &$supervisors): void {
                foreach ($overdue as $task) {
                    $subject = "task:{$task->id}:due:{$task->due_date->timestamp}";
                    $assignees = $tasks->taskRecipients($task)
                        ->flatMap(fn (User $user) => $recipients->person($user, $hotel->id));

                    $notices->deliver("{$subject}:assignee", $assignees, new TaskOverdueNotification($task, TaskOverdueNotification::ASSIGNEE));

                    if ($task->due_date->lte($supervisorsAfter)) {
                        $supervisors ??= $recipients->forKind(NotificationKind::TASK_OVERDUE, $hotel->id);
                        $notices->deliver(
                            "{$subject}:supervisors",
                            $supervisors->reject(fn (User $user) => $assignees->contains(fn (User $assignee) => $assignee->is($user))),
                            new TaskOverdueNotification($task, TaskOverdueNotification::SUPERVISORS),
                        );
                    }
                }
            });
    }
}
