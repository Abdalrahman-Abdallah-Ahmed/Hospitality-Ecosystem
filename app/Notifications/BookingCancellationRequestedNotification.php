<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Booking;
use App\Models\Task;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the holders of bookings.update_status when a guest asks the
 * Concierge to cancel a booking (SPEC-043; spec 037, E3). The Concierge never cancels one itself, so the request
 * waits for staff in the cancellation queue until someone answers it.
 */
class BookingCancellationRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * A request deleted before the queue gets to it has nothing left to announce.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Task $task)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::BOOKING_CANCELLATION_REQUESTED;
    }

    public function hotelId(): ?string
    {
        return $this->task->hotel_id;
    }

    public function title(): string
    {
        $booking = $this->booking();

        return __('notifications.booking_cancellation_requested_title', ['item' => $booking?->item_name, 'reference' => $booking?->reference]);
    }

    public function body(): string
    {
        return __('notifications.booking_cancellation_requested_body', ['hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'tasks', 'id' => $this->task->id];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking();
        $guest = $this->task->guest()->withoutGlobalScope('hotel')->first();
        $when = trim(($booking?->scheduled_date?->toDateString() ?? '').' '.substr((string) $booking?->scheduled_time, 0, 5));

        return (new MailMessage)
            ->subject($this->title())
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('A guest has asked to cancel a booking. It stays as it is until someone approves or declines the request.'))
            ->line(__('Guest: :guest', ['guest' => trim(($guest?->first_name ?? '').' '.($guest?->last_name ?? ''))]))
            ->line(__('Booking: :item, reference :reference', ['item' => $booking?->item_name, 'reference' => $booking?->reference]))
            ->line(__('When: :when', ['when' => $when !== '' ? $when : __('not scheduled')]))
            ->line(__('Party: :pax', ['pax' => $booking?->pax]))
            ->line(__('Reason given: :reason', ['reason' => $this->task->description ?: __('none')]));
    }

    private function booking(): ?Booking
    {
        return $this->task->booking()->withoutGlobalScope('hotel')->first();
    }
}
