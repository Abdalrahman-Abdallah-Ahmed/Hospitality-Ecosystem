<?php

namespace App\Notifications\Concerns;

use App\Enums\NotificationKind;
use App\Models\Hotel;
use App\Services\Notifications\NotificationChannels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Channels from the notice's kind and the user's email preference (spec 037,
 * FR-007, FR-014 – FR-016), with retries and a logged failure (FR-012). The
 * billing notices use this alone; every other staff notice uses RoutedByKind,
 * which adds the delivery-time recheck.
 */
trait ChannelsByKind
{
    /** Set when the notice is sent: see noticeHotel(). */
    private ?Hotel $noticeHotelCache = null;

    /** Attempts per channel before the notice is given up. */
    public int $tries = 3;

    /** @var list<int> seconds between attempts */
    public array $backoff = [10, 60];

    abstract public function kind(): NotificationKind;

    /**
     * Email only when the user, else the hotel, else the platform wants it,
     * and not in the user's quiet hours unless the notice needs someone now
     * (spec 039, FR-029, FR-033). Decided when the notice is sent, so an email
     * dropped in quiet hours is never sent later.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $kind = $this->kind();
        $channels = app(NotificationChannels::class);
        $hotel = $this->noticeHotel();

        return array_values(array_filter(
            $kind->channels(),
            fn (string $channel) => $channel !== 'mail' || (
                $channels->email($notifiable, $kind, $hotel)
                && ($kind->passesQuietHours() || ! $channels->inQuietHours($notifiable, $hotel))
            ),
        ));
    }

    /**
     * The hotel the notice belongs to, with its account, or null for an
     * account notice. Loaded once per notification, however many
     * recipients and channels ask.
     */
    protected function noticeHotel(): ?Hotel
    {
        $id = method_exists($this, 'hotelId') ? $this->hotelId() : null;

        if ($id === null) {
            return null;
        }

        if (($this->noticeHotelCache?->getKey()) !== $id) {
            $this->noticeHotelCache = Hotel::withTrashed()->with('hotelGroup')->find($id);
        }

        return $this->noticeHotelCache;
    }

    /** No notice text in the log: only what and to whom. */
    public function failed(Throwable $exception): void
    {
        Log::warning('A notification could not be delivered.', [
            'kind' => $this->kind()->value,
            'exception' => $exception::class,
        ]);
    }
}
