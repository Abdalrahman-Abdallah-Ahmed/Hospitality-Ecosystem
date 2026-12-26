<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email form of a booking update (spec 048): the same fixed text as the
 * WhatsApp message, from the hotel. Not queued: SendBookingUpdateJob already
 * runs on the queue and records the outcome.
 */
class BookingUpdateNotification extends Notification
{
    public function __construct(
        public string $hotelName,
        public string $subject,
        public string $text,
        string $language,
    ) {
        $this->locale = $language;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), $this->hotelName)
            ->subject($this->subject)
            ->lines(explode("\n", $this->text));
    }
}
