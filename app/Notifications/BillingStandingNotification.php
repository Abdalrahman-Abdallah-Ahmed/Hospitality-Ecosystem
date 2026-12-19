<?php

namespace App\Notifications;

use App\Enums\BillingNoticeKind;
use App\Enums\NotificationKind;
use App\Enums\QueueLane;
use App\Notifications\Concerns\ChannelsByKind;
use App\Support\Billing\AccountRecipients;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifications;

/**
 * An account's billing standing changed, or is about to (spec 036, FR-024):
 * grace started, a reminder before it ends, billing suspension, a reminder
 * before the subscription ends, its end, and service restored. Sent to the
 * owner and every admin by mail and in the in-app list. English only (plan,
 * Complexity Tracking).
 */
class BillingStandingNotification extends Notification implements ShouldQueue
{
    use ChannelsByKind, Queueable;

    /** @param  array<string, scalar|null|array<mixed>>  $facts  dates and overdue totals the client may show */
    public function __construct(
        public BillingNoticeKind $kind,
        public string $accountId,
        public array $facts = [],
    ) {
        $this->onQueue(QueueLane::DEFAULT->value);
        $this->afterCommit();
    }

    /**
     * Send to the account's owner and admins once the transaction commits: the
     * facts are read now, under the caller's lock, the recipients after commit
     * so the row lock is not held for them (the CreditAlerts pattern).
     *
     * @param  array<string, scalar|null|array<mixed>>  $facts
     */
    public static function toAccount(string $accountId, BillingNoticeKind $kind, array $facts): void
    {
        $notice = new self($kind, $accountId, $facts);

        DB::afterCommit(fn () => Notifications::send(AccountRecipients::for($accountId), $notice));
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::BILLING_STANDING;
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
            'account_id' => $this->accountId,
            ...$this->facts,
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return "billing.{$this->kind->value}";
    }

    private function title(): string
    {
        return __("billing.standing_{$this->kind->value}_title");
    }

    private function body(): string
    {
        return __("billing.standing_{$this->kind->value}_body");
    }
}
