<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A hotel's morning summary (spec 037, N12 and N13), in the inbox only: the
 * day's arrivals with no room assigned, or yesterday's planned guest
 * messages that were not sent, counted by reason.
 */
class DailySummaryNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * @param  array<string, mixed>  $items  reservations for arrivals; counts by reason for skipped messages
     */
    public function __construct(
        public NotificationKind $summary,
        public string $hotel,
        public string $date,
        public int $count,
        public array $items,
    ) {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return $this->summary;
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }

    public function title(): string
    {
        return __("notifications.{$this->key()}_title");
    }

    public function body(): string
    {
        return __("notifications.{$this->key()}_body", [
            'hotel' => $this->hotelName(),
            'count' => $this->count,
        ]);
    }

    public function extra(): array
    {
        return ['date' => $this->date, 'count' => $this->count, 'items' => $this->items];
    }

    private function key(): string
    {
        return str_replace('.', '_', $this->summary->value);
    }
}
