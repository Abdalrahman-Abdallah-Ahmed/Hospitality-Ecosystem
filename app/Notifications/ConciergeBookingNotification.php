<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Booking;
use App\Notifications\Concerns\RoutedByKind;
use App\Services\Bookings\BookingUpdates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the holders of bookings.update_status when the Concierge takes an
 * activity booking (spec 048): one that waits for their answer, with one
 * reminder if it gets none, or one confirmed at once, for information.
 */
class ConciergeBookingNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RoutedByKind {
        toMail as private noticeMail;
    }

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Booking $booking,
        public NotificationKind $noticeKind,
        public bool $reminder = false,
    ) {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return $this->noticeKind;
    }

    public function hotelId(): ?string
    {
        return $this->booking->hotel_id;
    }

    /**
     * Nobody is asked to answer a booking that was answered meanwhile.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($this->noticeKind === NotificationKind::BOOKING_APPROVAL_NEEDED && ! $this->booking->isAwaitingApproval()) {
            return false;
        }

        return $this->routedShouldSend($notifiable);
    }

    public function title(): string
    {
        return __("notifications.{$this->textKey()}_title", ['item' => $this->booking->item_name, 'reference' => $this->booking->reference]);
    }

    public function body(): string
    {
        return __("notifications.{$this->textKey()}_body", ['hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'bookings', 'id' => $this->booking->id];
    }

    public function extra(): array
    {
        return $this->reminder ? ['reminder' => true] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $guest = $this->booking->guest()->withoutGlobalScope('hotel')->first();
        ['date' => $date, 'time' => $time] = BookingUpdates::scheduleOf($this->booking);

        return $this->noticeMail($notifiable)
            ->line(__('notifications.concierge_booking_details', [
                'guest' => trim("{$guest?->first_name} {$guest?->last_name}") ?: '-',
                'when' => trim("{$date} {$time}") ?: __('notifications.concierge_booking_no_date'),
                'pax' => $this->booking->pax,
            ]));
    }

    private function textKey(): string
    {
        return match (true) {
            $this->reminder => 'booking_approval_reminder',
            $this->noticeKind === NotificationKind::BOOKING_APPROVAL_NEEDED => 'booking_approval_needed',
            default => 'booking_concierge_confirmed',
        };
    }
}
