<?php

namespace App\Notifications;

use App\Enums\EscalationRequestType;
use App\Enums\NotificationKind;
use App\Models\Task;

/**
 * A guest asked to see, or to forget, what the hotel remembers about them
 * (spec 037, N2): sent to the holders of guest_memories.delete, who can act
 * on it from the guest's memory panel. Never names a memory (FR-010).
 */
class GuestMemoryRequestNotification extends GuestEscalatedNotification
{
    public function __construct(Task $task, public EscalationRequestType $requestType)
    {
        parent::__construct($task);
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::GUEST_MEMORY_REQUEST;
    }

    public function title(): string
    {
        return __('notifications.guest_memory_request_title');
    }

    public function body(): string
    {
        $variant = $this->requestType === EscalationRequestType::SEE_MEMORIES ? 'see' : 'forget';

        return __("notifications.guest_memory_request_body_{$variant}", ['guest' => $this->guestName(), 'hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'guests', 'id' => $this->task->guest_id];
    }

    public function extra(): array
    {
        return ['guest_id' => $this->task->guest_id, 'request_type' => $this->requestType->value];
    }
}
