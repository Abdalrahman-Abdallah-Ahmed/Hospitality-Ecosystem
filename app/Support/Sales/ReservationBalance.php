<?php

namespace App\Support\Sales;

use App\Enums\ReservationPaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;

/**
 * What a reservation has been paid and what is left (spec 051), worked out
 * from its value and its payments that are not voided, and never stored.
 *
 * A value of 0 or null is not known: there is nothing left to work out, no
 * limit, and the reservation is never Paid. Compared in whole cents.
 */
final class ReservationBalance
{
    private function __construct(
        public readonly string $paid,
        /** Null when the reservation has no value. */
        public readonly ?string $left,
        public readonly ReservationPaymentStatus $status,
        public readonly bool $canBePaid,
    ) {}

    public static function of(mixed $value, mixed $paid, ReservationStatus $status): self
    {
        $valueCents = self::cents($value);
        $paidCents = self::cents($paid);
        $leftCents = $valueCents > 0 ? max(0, $valueCents - $paidCents) : null;

        return new self(
            self::money($paidCents),
            $leftCents === null ? null : self::money($leftCents),
            match (true) {
                $paidCents === 0 => ReservationPaymentStatus::NOT_PAID,
                $leftCents === 0 => ReservationPaymentStatus::PAID,
                default => ReservationPaymentStatus::PARTLY_PAID,
            },
            $status !== ReservationStatus::CANCELLED && $leftCents !== 0,
        );
    }

    /**
     * From a reservation loaded with its `paid_amount`.
     */
    public static function for(Reservation $reservation): self
    {
        return self::of($reservation->reservation_value, $reservation->paid_amount, $reservation->status);
    }

    public static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
