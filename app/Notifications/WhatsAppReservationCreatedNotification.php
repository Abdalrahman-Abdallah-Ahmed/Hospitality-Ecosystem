<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Reservation;
use App\Notifications\Concerns\RoutedByKind;
use App\Support\Localization\Labels;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the holders of reservations.view when a reservation is created
 * through WhatsApp, so a booking nobody typed into the system still gets a
 * human's eyes (spec 037, E4: in-app, email only if the user asks for it).
 */
class WhatsAppReservationCreatedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * A reservation deleted before the queue gets to it has nothing left to
     * announce.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Reservation $reservation)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::RESERVATION_WHATSAPP_CREATED;
    }

    public function hotelId(): ?string
    {
        return $this->reservation->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.reservation_whatsapp_created_title', ['reference' => $this->reservation->reservation_id]);
    }

    public function body(): string
    {
        return __('notifications.reservation_whatsapp_created_body', ['hotel' => $this->hotelName()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'reservations', 'id' => $this->reservation->id];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reservation = $this->reservation;
        $guest = $reservation->guest;

        $mail = (new MailMessage)
            ->subject($this->title())
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body())
            ->line(__('**Reservation:** :reference', ['reference' => $reservation->reservation_id]))
            ->line(__('**Guest:** :guest', ['guest' => trim("{$guest->first_name} {$guest->last_name} ({$guest->phone_number})")]))
            ->line(__('**Stay:** :arrival to :departure', ['arrival' => $reservation->arrival_date->format('Y-m-d'), 'departure' => $reservation->departure_date->format('Y-m-d')]))
            ->line(__('**Guests:** :adults adults, :children children', ['adults' => $reservation->adults, 'children' => $reservation->children]))
            ->line(__('**Status:** :status', ['status' => Labels::enum($reservation->status)]));

        // One line per room type: "2 × Deluxe — 101, unassigned".
        $reservation->reservationRooms()->active()->with(['roomType', 'room'])->get()
            ->groupBy('room_type_id')
            ->each(function ($lines) use ($mail) {
                $rooms = $lines->map(fn ($line) => $line->room?->room_number ?? __('words.unassigned'))->implode(', ');
                $mail->line(__('**Rooms:** :rooms', ['rooms' => "{$lines->count()} × {$lines->first()->roomType?->name} — {$rooms}"]));
            });

        if ($reservation->special_requests) {
            $mail->line(__('**Special requests:** :requests', ['requests' => $reservation->special_requests]));
        }

        return $mail;
    }
}
