<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Enums\QueueLane;
use App\Notifications\Concerns\ChannelsByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;

/**
 * An account has used 80 % of its period's AI credits, or has none left
 * (spec 035, FR-024). Sent by mail and kept in the user's in-app list; each
 * channel is its own queued job, so a mail failure never loses the in-app one.
 * English only (plan, Complexity Tracking).
 */
class CreditThresholdNotification extends Notification implements ShouldQueue
{
    use ChannelsByKind, Queueable;

    public function __construct(
        public int $threshold,
        public int $balance,
        public string $accountId,
    ) {
        $this->onQueue(QueueLane::DEFAULT->value);
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::CREDITS_THRESHOLD;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'hotel_id' => null,
            'link' => null,
            'title' => $this->title(),
            'body' => $this->body(),
            'threshold' => $this->threshold,
            'balance' => $this->balance,
            'account_id' => $this->accountId,
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return 'credits.threshold';
    }

    // 80 and 100 keep their own texts; any other level the owner chose uses
    // the general one (spec 039).
    private function title(): string
    {
        return $this->text('title');
    }

    private function body(): string
    {
        return $this->text('body');
    }

    private function text(string $part): string
    {
        $own = "billing.credits_threshold_{$this->threshold}_{$part}";

        return Lang::has($own) ? __($own) : __("billing.credits_threshold_{$part}", ['percent' => $this->threshold]);
    }
}
