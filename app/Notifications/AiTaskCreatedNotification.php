<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the holders of tasks.update when one of the AI agents creates a
 * task, so work the AI raised on its own never sits unnoticed in the task
 * list (spec 037, E2).
 */
class AiTaskCreatedNotification extends Notification implements ShouldQueue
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
        return NotificationKind::TASK_AI_CREATED;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.task_ai_created_title', ['title' => $this->task->title]);
    }

    public function body(): string
    {
        return __('notifications.task_ai_created_body', ['hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return TaskMail::describe(
            (new MailMessage)
                ->subject($this->title())
                ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
                ->line(__('The AI assistant created a new task at :hotel.', ['hotel' => $this->task->hotel->name])),
            $this->task,
        );
    }
}
