<?php

namespace App\Listeners;

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Services\Vouchers\ReservationVoucherEligibility;
use App\Services\Vouchers\VoucherEmailRequests;
use App\Services\Vouchers\VoucherTemplateResolver;
use App\Support\Imports\ReservationImportContext;
use App\Support\Settings\HotelSettings;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The hotel's automatic voucher email (spec 039, FR-050, FR-051): sent once
 * per reservation, on its first confirmation, to the primary guest, when the
 * hotel switched it on. An import never sends it. Runs after the commit, so
 * the guests are attached, and never fails the save.
 */
class ReservationVoucherAutoSend
{
    /** One key per reservation: a later confirmation finds it and sends nothing. */
    public const REQUEST_KEY = 'auto-confirmation';

    public function __construct(
        private readonly VoucherEmailRequests $requests,
        private readonly VoucherTemplateResolver $resolver,
        private readonly ReservationVoucherEligibility $eligibility,
    ) {}

    public function handle(Reservation $reservation): void
    {
        if (! $this->justConfirmed($reservation) || ReservationImportContext::running()) {
            return;
        }

        DB::afterCommit(fn () => rescue(
            fn () => TenantContext::runForHotel($reservation->hotel_id, fn () => $this->send($reservation->fresh())),
            report: true,
        ));
    }

    private function justConfirmed(Reservation $reservation): bool
    {
        return $reservation->status === ReservationStatus::CONFIRMED
            && ($reservation->wasRecentlyCreated || $reservation->wasChanged('status'));
    }

    private function send(?Reservation $reservation): void
    {
        $hotel = $reservation?->hotel;

        if (! $hotel || ! HotelSettings::for($hotel)->get('vouchers.auto_send_on_confirmation')) {
            return;
        }

        $guest = $reservation->primaryGuest();

        // An address typed in chat was never checked: one mistyped would send a
        // stranger the guest's details. Staff can still send it by hand.
        $email = $guest?->email_from_chat ? null : $guest?->email;

        if (! $email || ! $this->eligibility->isEligible($reservation)) {
            return;
        }

        [$template, $language] = $this->resolver->resolve($reservation, null);

        $this->requests->request($reservation, $email, self::REQUEST_KEY, $template, $language, [
            'template_id' => null,
            'show_total' => false,
            'overrides' => [],
            'staff_note' => null,
        ], null);
    }
}
