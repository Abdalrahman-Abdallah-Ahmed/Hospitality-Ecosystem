<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\Reservation;
use App\Models\VoucherEmailRequest;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A reservation voucher email could not be delivered (spec 037, N6): told to
 * the user who asked for it and to the holders of reservations.voucher_email.
 * Names the reservation, never the guest's email address.
 */
class VoucherEmailFailedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public VoucherEmailRequest $request)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::VOUCHER_EMAIL_FAILED;
    }

    public function hotelId(): ?string
    {
        return $this->request->hotel_id;
    }

    public function title(): string
    {
        return __('notifications.voucher_email_failed_title', ['reference' => $this->reference()]);
    }

    public function body(): string
    {
        return __('notifications.voucher_email_failed_body', [
            'reference' => $this->reference(),
            'hotel' => $this->hotelName(),
        ]);
    }

    public function link(): ?array
    {
        return ['resource' => 'reservations', 'id' => $this->request->reservation_id];
    }

    public function extra(): array
    {
        return ['reason' => $this->request->status_reason];
    }

    private function reference(): ?string
    {
        return Reservation::withoutGlobalScope('hotel')->withTrashed()->find($this->request->reservation_id)?->reservation_id;
    }
}
