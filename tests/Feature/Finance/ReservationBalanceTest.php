<?php

use App\Enums\ReservationPaymentStatus;
use App\Enums\ReservationStatus;
use App\Support\Sales\ReservationBalance;

it('works out what is left from the value and what was paid', function (mixed $value, mixed $paid, ReservationStatus $status, string $paidText, ?string $left, string $label, bool $canBePaid) {
    $balance = ReservationBalance::of($value, $paid, $status);

    expect([$balance->paid, $balance->left, $balance->status, $balance->canBePaid])
        ->toBe([$paidText, $left, ReservationPaymentStatus::from($label), $canBePaid]);
})->with([
    'nothing paid' => ['600.00', null, ReservationStatus::CONFIRMED, '0.00', '600.00', 'not_paid', true],
    'partly paid' => ['600.00', '200.00', ReservationStatus::CONFIRMED, '200.00', '400.00', 'partly_paid', true],
    'paid in full' => ['600.00', '600.00', ReservationStatus::CHECKED_OUT, '600.00', '0.00', 'paid', false],
    'value lowered below what was paid' => ['500.00', '600.00', ReservationStatus::CONFIRMED, '600.00', '0.00', 'paid', false],
    'cents add up' => ['0.30', 0.10 + 0.20, ReservationStatus::CONFIRMED, '0.30', '0.00', 'paid', false],
    'cancelled, nothing paid' => ['600.00', null, ReservationStatus::CANCELLED, '0.00', '600.00', 'not_paid', false],
    'cancelled, partly paid' => ['600.00', '200.00', ReservationStatus::CANCELLED, '200.00', '400.00', 'partly_paid', false],
    'no value, nothing paid' => [null, null, ReservationStatus::PENDING, '0.00', null, 'not_paid', true],
    'value 0 is never paid' => ['0.00', '200.00', ReservationStatus::CONFIRMED, '200.00', null, 'partly_paid', true],
    'no value, cancelled' => ['0.00', '200.00', ReservationStatus::CANCELLED, '200.00', null, 'partly_paid', false],
]);
