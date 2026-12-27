<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The account owner's statement for a billing period that just closed
 * (spec 037, N16): AI credits used, top-ups bought and payments recorded.
 * By email only; the owner may switch it off.
 */
class MonthlyStatementNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * @param  array{from: string, to: string, credits_used: int, topups: int, payments: int, paid: array<string, int>}  $statement
     */
    public function __construct(public array $statement)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::BILLING_STATEMENT;
    }

    public function hotelId(): ?string
    {
        return null;
    }

    public function title(): string
    {
        return __('notifications.billing_statement_title');
    }

    public function body(): string
    {
        return __('notifications.billing_statement_body', [
            'from' => $this->statement['from'],
            'to' => $this->statement['to'],
            'used' => $this->statement['credits_used'],
            'topups' => $this->statement['topups'],
            'payments' => $this->statement['payments'],
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title())
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body());

        foreach ($this->statement['paid'] as $currency => $minor) {
            $mail->line(__('Paid in :currency: :amount', ['currency' => $currency, 'amount' => number_format($minor / 100, 2)]));
        }

        return $mail;
    }
}
