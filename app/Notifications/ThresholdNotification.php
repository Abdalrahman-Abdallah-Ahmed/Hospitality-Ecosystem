<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A hotel is near or at one of its limits (spec 039): the AI concierge's
 * daily message cap (`ai_cap.*`) or the monthly credit limit its owner set
 * (`credit_limit.*`). For the hotel's admins and the account owner only, who
 * can raise it. Counts only, never guest text or a provider cost.
 */
class ThresholdNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public function __construct(
        public NotificationKind $noticeKind,
        public string $hotelIdValue,
        public int $used,
        public int $limit,
    ) {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return $this->noticeKind;
    }

    public function hotelId(): ?string
    {
        return $this->hotelIdValue;
    }

    public function title(): string
    {
        return __("notifications.{$this->textKey()}_title", ['hotel' => $this->hotelName()]);
    }

    public function body(): string
    {
        return __("notifications.{$this->textKey()}_body", [
            'hotel' => $this->hotelName(),
            'used' => $this->used,
            'cap' => $this->limit,
            'limit' => $this->limit,
        ]);
    }

    /** The settings section where the limit is raised. */
    public function link(): ?array
    {
        $section = in_array($this->noticeKind, [NotificationKind::AI_CAP_NEAR, NotificationKind::AI_CAP_REACHED], true)
            ? 'ai_concierge'
            : 'credit_budget';

        return ['resource' => 'settings', 'id' => $section];
    }

    public function extra(): array
    {
        return ['used' => $this->used, 'limit' => $this->limit];
    }

    /** `ai_cap.near` reads `notifications.ai_cap_near_*`. */
    private function textKey(): string
    {
        return str_replace('.', '_', $this->noticeKind->value);
    }
}
