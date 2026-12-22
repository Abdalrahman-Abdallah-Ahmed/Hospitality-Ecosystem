<?php

namespace App\Services;

use App\Enums\EscalationRequestType;
use App\Enums\NotificationKind;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Task;
use App\Models\TaskNotificationReceipt;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AiTaskCreatedNotification;
use App\Notifications\BookingCancellationRequestedNotification;
use App\Notifications\ConciergeBookingNotification;
use App\Notifications\GuestEscalatedNotification;
use App\Notifications\GuestMemoryRequestNotification;
use App\Notifications\HousekeepingRoutingNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\WhatsAppReservationCreatedNotification;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Decides who is told when a task or reservation is created.
 *
 * Called from the code paths that create records on purpose (the task
 * endpoint, the AI tools, housekeeping and maintenance) rather than from a
 * model observer, so seeders and CSV imports never email real people.
 *
 * A task's notice goes to its assignee or, for a task assigned only to the
 * hotel's Housekeeping or Maintenance team, to that team's members. A receipt
 * per task and person makes it one notice per assignment, whatever is resaved
 * or retried (FR-026, FR-027).
 *
 * Every other notice goes to the users who hold the permission to act on it
 * (spec 037), through NotificationRecipients, once per event.
 */
class CreationNotificationService
{
    public function __construct(
        private readonly NotificationRecipients $recipients,
        private readonly StaffNotices $notices,
    ) {}

    /**
     * The assignee always hears about their task. Holders of tasks.update
     * also hear about it when an AI agent created it.
     */
    public function taskCreated(Task $task, bool $createdByAi): void
    {
        $this->notifyRecipients($task, $this->taskRecipients($task));

        if ($createdByAi) {
            $this->send(NotificationKind::TASK_AI_CREATED, "task:{$task->id}", $task->hotel_id, new AiTaskCreatedNotification($task));
        }
    }

    /**
     * The Concierge escalated a guest to staff (spec 037, FR-017): the
     * assignee hears about the task, and the holders of conversations.view
     * (or of guest_memories.delete, for a memory request) hear about the guest.
     */
    public function guestEscalated(Task $task, ?EscalationRequestType $requestType): void
    {
        $this->notifyRecipients($task, $this->taskRecipients($task));

        $notification = $requestType === null
            ? new GuestEscalatedNotification($task)
            : new GuestMemoryRequestNotification($task, $requestType);

        $this->send($notification->kind(), "escalation:{$task->id}", $task->hotel_id, $notification);
    }

    /**
     * The task's assignee or team changed: whoever it moved away from can be
     * told again if it ever comes back to them, and whoever it moved to is
     * told now — unless they already were (a team member it was narrowed to).
     *
     * @param  array<string, mixed>  $before  the task's attributes before the change
     */
    public function taskReassigned(Task $task, array $before): void
    {
        if (($before['assigned_to_user_id'] ?? null) === $task->assigned_to_user_id
            && ($before['assigned_to_team_id'] ?? null) === $task->assigned_to_team_id) {
            return;
        }

        $recipients = $this->taskRecipients($task);

        TaskNotificationReceipt::query()
            ->where('task_id', $task->id)
            ->whereNotIn('user_id', $recipients->pluck('id'))
            ->delete();

        $this->notifyRecipients($task, $recipients);
    }

    /**
     * An automatic task could not be routed to anyone. Holders of
     * teams.update hear about it once per hotel, day and cause (FR-029).
     *
     * @param  'no_team'|'no_members'  $cause
     */
    public function routingProblem(Hotel $hotel, string $cause, Task $task): void
    {
        $now = CarbonImmutable::now($hotel->timezone);
        $key = "hk-routing:{$hotel->id}:{$now->toDateString()}:{$cause}";

        if (! Cache::add($key, true, $now->endOfDay())) {
            return;
        }

        $this->send(
            NotificationKind::TASK_ROUTING_PROBLEM,
            "{$hotel->id}:{$now->toDateString()}:{$cause}",
            $hotel->id,
            new HousekeepingRoutingNotification($hotel, $cause, $task),
        );
    }

    /**
     * Whether a task's team (or lack of one) leaves nobody to tell, for the
     * routing alert. Null when someone will be told.
     *
     * @return 'no_team'|'no_members'|null
     */
    public function routingGap(Task $task): ?string
    {
        if ($task->assigned_to_user_id !== null) {
            return null;
        }

        if ($task->assigned_to_team_id === null) {
            return 'no_team';
        }

        return $this->taskRecipients($task)->isEmpty() ? 'no_members' : null;
    }

    public function whatsAppReservationCreated(Reservation $reservation): void
    {
        $this->send(
            NotificationKind::RESERVATION_WHATSAPP_CREATED,
            "reservation:{$reservation->id}",
            $reservation->hotel_id,
            new WhatsAppReservationCreatedNotification($reservation),
        );
    }

    /**
     * A guest asked to cancel a booking: holders of bookings.update_status
     * are told once (spec Q4). This replaces taskCreated(..., createdByAi:
     * true) for these requests, so staff get one notice about it, not a
     * booking one and a generic "AI created a task" one. Called only when the
     * request is new. With nobody to tell, the request still waits in the
     * queue, and the gap is logged by NotificationRecipients.
     */
    public function bookingCancellationRequested(Task $task): void
    {
        $this->send(
            NotificationKind::BOOKING_CANCELLATION_REQUESTED,
            "task:{$task->id}",
            $task->hotel_id,
            new BookingCancellationRequestedNotification($task),
        );
    }

    /**
     * The Concierge took a booking (spec 048): the holders of
     * bookings.update_status are told once, whether it waits for them or was
     * confirmed at once.
     */
    public function conciergeBookingCreated(Booking $booking): void
    {
        $kind = $booking->isAwaitingApproval() ? NotificationKind::BOOKING_APPROVAL_NEEDED : NotificationKind::BOOKING_CONCIERGE_CONFIRMED;

        $this->send($kind, "booking:{$booking->id}", $booking->hotel_id, new ConciergeBookingNotification($booking, $kind));
    }

    /** The one reminder of a booking still waiting (BookingService::claimApprovalReminder). */
    public function conciergeBookingReminder(Booking $booking): void
    {
        $kind = NotificationKind::BOOKING_APPROVAL_NEEDED;

        $this->send($kind, "booking:{$booking->id}:reminder", $booking->hotel_id, new ConciergeBookingNotification($booking, $kind, reminder: true));
    }

    /**
     * The assigned person; or, when only a team is assigned and it is the
     * hotel's active Housekeeping or Maintenance team, its members. Other
     * teams are not fanned out to (today's behavior).
     *
     * @return Collection<int, User>
     */
    public function taskRecipients(Task $task): Collection
    {
        if ($task->assigned_to_user_id !== null) {
            return User::whereKey($task->assigned_to_user_id)->get();
        }

        if ($task->assigned_to_team_id === null) {
            return collect();
        }

        $hotel = Hotel::find($task->hotel_id);
        $fanOutTeams = array_filter([$hotel?->housekeeping_team_id, $hotel?->maintenance_team_id]);

        if (! in_array($task->assigned_to_team_id, $fanOutTeams, true)) {
            return collect();
        }

        $active = Team::withoutGlobalScope('hotel')
            ->whereKey($task->assigned_to_team_id)
            ->where('is_active', true)
            ->exists();

        return $active ? User::where('team_id', $task->assigned_to_team_id)->get() : collect();
    }

    /**
     * @param  Collection<int, User>  $users
     */
    private function notifyRecipients(Task $task, Collection $users): void
    {
        foreach ($users as $user) {
            $inserted = TaskNotificationReceipt::query()->insertOrIgnore([
                'id' => (string) str()->uuid(),
                'task_id' => $task->id,
                'user_id' => $user->id,
                'notified_at' => now(),
            ]);

            if ($inserted === 1) {
                $user->notify(new TaskAssignedNotification($task));
            }
        }
    }

    /** The kind's permission holders in the hotel, each told once about this event. */
    private function send(NotificationKind $kind, string $subject, string $hotelId, BaseNotification $notification): void
    {
        $this->notices->deliver($subject, $this->recipients->forKind($kind, $hotelId), $notification);
    }
}
