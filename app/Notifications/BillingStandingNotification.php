<?php

namespace App\Notifications;

use App\Enums\BillingNoticeKind;
use App\Enums\NotificationKind;
use App\Enums\QueueLane;
use App\Models\User;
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
 * owner and every admin by mail and in the in-app list. The notices of specs
 * 044 and 045 are in English and Arabic, the older ones in English only.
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
            ->line($this->body($this->factsFor($notifiable)));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $facts = $this->factsFor($notifiable);

        return [
            'hotel_id' => null,
            'link' => null,
            'title' => $this->title(),
            'body' => $this->body($facts),
            'account_id' => $this->accountId,
            ...$facts,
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

    /**
     * A notice about a breach is built from the limit it names: the hotels
     * sentence, the rooms sentence that names a hotel, or the same without it.
     *
     * @param  array<string, scalar|null|array<mixed>>  $facts
     */
    private function body(array $facts): string
    {
        $key = "billing.standing_{$this->kind->value}_body";

        if (! isset($facts['limit'])) {
            return __($key);
        }

        $replace = ['plan' => $facts['plan'] ?? '', 'max' => $facts['max'] ?? '', 'current' => $facts['current'] ?? '', 'hotel' => $facts['hotel']['name'] ?? ''];

        return __($facts['limit'] === 'hotels' ? "{$key}_hotels" : ($facts['hotel'] ? "{$key}_rooms" : "{$key}_rooms_unnamed"), $replace);
    }

    /**
     * The facts as this recipient may see them: a notice reaches every admin of
     * any hotel in the account, but names a hotel, and how many rooms it holds,
     * only to someone who can open it (constitution III). Both the mail and the
     * stored inbox data go through here.
     *
     * @return array<string, scalar|null|array<mixed>>
     */
    private function factsFor(object $notifiable): array
    {
        $facts = $this->facts;

        if (! isset($facts['hotel'])) {
            return $facts;
        }

        $reach = $notifiable instanceof User ? $notifiable->accessibleHotelIds() : [];

        if ($reach !== null && ! in_array($facts['hotel']['id'], $reach, true)) {
            $facts['hotel'] = null;
            unset($facts['current']);
        }

        return $facts;
    }
}
