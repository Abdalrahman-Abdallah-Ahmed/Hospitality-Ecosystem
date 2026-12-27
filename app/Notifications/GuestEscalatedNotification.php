<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Guest;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The Concierge handed a guest to staff (spec 037, N1): sent to the holders
 * of conversations.view, who can read the conversation and answer. Names the
 * guest and the hotel, never the conversation text (FR-010).
 */
class GuestEscalatedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $task)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::GUEST_ESCALATED;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.guest_escalated_title');
    }

    public function body(): string
    {
        return __('notifications.guest_escalated_body', ['guest' => $this->guestName(), 'hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    public function extra(): array
    {
        return ['guest_id' => $this->task->guest_id];
    }

    protected function guestName(): string
    {
        $guest = Guest::withoutGlobalScope('hotel')->find($this->task->guest_id);

        return trim(($guest?->first_name ?? '').' '.($guest?->last_name ?? '')) ?: __('A guest');
    }
}
