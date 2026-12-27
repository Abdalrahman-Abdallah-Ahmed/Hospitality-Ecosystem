<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Hotel;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the holders of teams.update (spec 037, E5) when an automatic
 * housekeeping or maintenance task has nobody to go to: no default team, or
 * a team with no members (FR-029).
 * At most once per hotel, day and cause.
 */
class HousekeepingRoutingNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  'no_team'|'no_members'  $cause
     */
    public function __construct(public Hotel $hotel, public string $cause, public Task $task)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::TASK_ROUTING_PROBLEM;
    }

    public function hotelId(): ?string
    {
        return $this->hotel->id;
    }

    public function title(): string
    {
        return __('notifications.task_routing_problem_title', ['hotel' => $this->hotel->name]);
    }

    public function body(): string
    {
        return __("notifications.task_routing_problem_body_{$this->cause}", ['title' => $this->task->title]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $problem = $this->cause === 'no_team'
            ? __('An automatic task ":title" has no team to go to, so nobody was told about it.', ['title' => $this->task->title])
            : __('An automatic task ":title" was assigned to a team with no members, so nobody was told about it.', ['title' => $this->task->title]);

        return (new MailMessage)
            ->subject(__('Unassigned task at :hotel: :title', ['hotel' => $this->hotel->name, 'title' => $this->task->title]))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($problem)
            ->line(__('Check the housekeeping and maintenance teams in the hotel settings, and add staff to those teams.'));
    }
}
