<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the staff member a new task is assigned to, by email and in the
 * in-app list (spec 037, E1).
 */
class TaskAssignedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * A task deleted before the queue gets to it has nothing left to announce.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $task)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::TASK_ASSIGNED;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.task_assigned_title', ['title' => $this->task->title]);
    }

    public function body(): string
    {
        return __('notifications.task_assigned_body', ['hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    /**
     * A task finished or cancelled before the queue got to it needs no one
     * (FR-028), and an assignee who lost the hotel is not told (spec 037).
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $status = $this->task->fresh()?->status;

        return $status !== null
            && ! in_array($status, [TaskStatus::COMPLETED, TaskStatus::CANCELLED], true)
            && $this->routedShouldSend($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return TaskMail::describe(
            (new MailMessage)
                ->subject(__('New task assigned to you: :title', ['title' => $this->task->title]))
                ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
                ->line(__('A new task has been assigned to you.')),
            $this->task,
        );
    }
}
