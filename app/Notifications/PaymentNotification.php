<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Enums\QueueLane;
use App\Notifications\Concerns\ChannelsByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account owner, by mail and in-app, that an order was paid,
 * however it was paid (spec 036, FR-024).
 *
 * English only (plan, Complexity Tracking).
 */
class PaymentNotification extends Notification implements ShouldQueue
{
    use ChannelsByKind, Queueable;

    public const RECEIVED = 'received';

    public function __construct(
        public string $kind,
        public string $accountId,
        public string $orderId,
        public int $totalMinor,
        public string $currency,
    ) {
        $this->onQueue(QueueLane::DEFAULT->value);
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::BILLING_PAYMENT;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__("billing.payment_{$this->kind}_notice_title"))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__("billing.payment_{$this->kind}_notice_body"));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'hotel_id' => null,
            'link' => null,
            'title' => __("billing.payment_{$this->kind}_notice_title"),
            'body' => __("billing.payment_{$this->kind}_notice_body"),
            'account_id' => $this->accountId,
            'order_id' => $this->orderId,
            'total_minor' => $this->totalMinor,
            'currency' => $this->currency,
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return "billing.payment_{$this->kind}";
    }
}
