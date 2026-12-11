<?php

namespace App\Notifications\Concerns;

use App\Services\Notifications\NotificationRecipients;
use App\Support\Settings\HotelSettings;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A staff notice of one NotificationKind (spec 037): channels and retries
 * from ChannelsByKind, a delivery-time recheck that the user still reaches
 * the hotel and still holds the permission (FR-003), and the stored inbox
 * envelope: title, body, hotel and link (FR-008).
 *
 * A class with its own shouldSend() combines it with routedShouldSend().
 */
trait RoutedByKind
{
    use ChannelsByKind;

    abstract public function hotelId(): ?string;

    abstract public function title(): string;

    abstract public function body(): string;

    /**
     * The record the notice concerns, for the client to open.
     *
     * @return array{resource: string, id: string}|null
     */
    public function link(): ?array
    {
        return null;
    }

    /**
     * Kind-specific facts stored beside the envelope.
     *
     * @return array<string, mixed>
     */
    public function extra(): array
    {
        return [];
    }

    /** The name of the notice's hotel, deleted or not, for its text. */
    protected function hotelName(): ?string
    {
        return $this->noticeHotel()?->name;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->routedShouldSend($notifiable);
    }

    /**
     * The recipient still reaches the hotel and holds the permission (FR-003),
     * and the hotel still uses this kind of notice (spec 039, FR-028).
     */
    public function routedShouldSend(object $notifiable): bool
    {
        $hotel = $this->noticeHotel();

        if ($hotel && ! HotelSettings::for($hotel)->kindEnabled($this->kind())) {
            return false;
        }

        return app(NotificationRecipients::class)->stillEligible($notifiable, $this->kind(), $this->hotelId());
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind()->value;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'hotel_id' => $this->hotelId(),
            'link' => $this->link(),
            ...$this->extra(),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body());
    }
}
