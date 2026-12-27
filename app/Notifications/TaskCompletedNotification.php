<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Someone else completed a task the user created (spec 037, N14): in the
 * creator's inbox only.
 */
class TaskCompletedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $task, public ?string $completedBy)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::TASK_COMPLETED;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.task_completed_title', ['title' => $this->task->title]);
    }

    public function body(): string
    {
        return __('notifications.task_completed_body', [
            'user' => $this->completedBy ?? __('A colleague'),
            'hotel' => $this->hotelName(),
        ]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }
}
