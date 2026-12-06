<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A new set of AI insights is ready for a hotel (spec 037, N11): in the
 * inbox of the holders of ai_insights.view, once per generation run.
 */
class InsightsReadyNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public function __construct(public string $hotel, public int $count)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::INSIGHTS_READY;
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }

    public function title(): string
    {
        return __('notifications.insights_ready_title');
    }

    public function body(): string
    {
        return __('notifications.insights_ready_body', ['hotel' => $this->hotelName()]);
    }

    public function extra(): array
    {
        return ['count' => $this->count];
    }
}
