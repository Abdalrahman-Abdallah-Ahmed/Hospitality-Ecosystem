<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * An open task passed its due date (spec 037, N3): first to its assignees,
 * then, two hours later, to the holders of tasks.update.
 */
class TaskOverdueNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public const ASSIGNEE = 'assignee';

    public const SUPERVISORS = 'supervisors';

    public bool $deleteWhenMissingModels = true;

    /** @param  self::ASSIGNEE|self::SUPERVISORS  $stage */
    public function __construct(public Task $task, public string $stage)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::TASK_OVERDUE;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.task_overdue_title', ['title' => $this->task->title]);
    }

    public function body(): string
    {
        $due = $this->task->due_date?->setTimezone($this->task->hotel->timezone ?? 'UTC')->format('Y-m-d H:i');

        return __("notifications.task_overdue_body_{$this->stage}", ['hotel' => $this->hotelName(), 'due' => $due]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    public function extra(): array
    {
        return ['due_date' => $this->task->due_date?->toIso8601String(), 'stage' => $this->stage];
    }

    /** A task closed before the queue got to it is no longer overdue. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $status = $this->task->fresh()?->status;

        return $status !== null
            && ! in_array($status, [TaskStatus::COMPLETED, TaskStatus::CANCELLED], true)
            && $this->routedShouldSend($notifiable);
    }
}
