<?php

namespace App\Services\Sales;

use App\Enums\ActorKind;
use App\Enums\MeterFeature;
use App\Enums\ReservationStatus;
use App\Enums\SaleCategory;
use App\Enums\SaleSource;
use App\Exceptions\DomainRuleException;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Sale;
use App\Models\Stay;
use App\Models\User;
use App\Services\BookingService;
use App\Services\Metering\MeteringService;
use App\Support\Audit\EventLogger;
use App\Support\HotelTime;
use App\Support\Sales\ReservationBalance;
use App\Support\Stays\RoomOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of sales (spec 049): add one by hand, mark a booking as
 * paid, record a payment on a reservation (spec 051), import a file, void a
 * mistake.
 *
 * Payment and status are independent, in both directions. Nothing here changes
 * a booking or a reservation, and no change to one writes or voids a sale.
 */
class SaleService
{
    private const INSERT_CHUNK = 500;

    public function __construct(
        private readonly BookingService $bookings,
        private readonly MeteringService $metering,
    ) {}

    /**
     * @param  array{item: string, category: string, amount: mixed, currency?: ?string, sold_at?: ?string, stay_id?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function add(Hotel $hotel, User $user, array $data): Sale
    {
        $soldAt = $this->soldAt($hotel, $data['sold_at'] ?? null);

        return Sale::create([
            'hotel_id' => $hotel->id,
            'item' => $data['item'],
            'category' => $data['category'],
            'amount' => $data['amount'],
            'currency' => strtoupper($data['currency'] ?? $hotel->currency),
            'sold_at' => $soldAt->utc(),
            'source' => SaleSource::MANUAL,
            'created_by_user_id' => $user->id,
            ...$this->stayFields($hotel, $data['stay_id'] ?? null, $soldAt),
        ]);
    }

    /**
     * Records the full payment of a booking. The booking is locked, so a
     * cancellation or a second payment at the same moment is decided one
     * after the other; the unique index is the last line of defence.
     *
     * @throws DomainRuleException|ValidationException
     */
    public function payBooking(Booking $booking, User $user, mixed $amount = null, ?string $soldAt = null): Sale
    {
        $hotel = $booking->hotel;
        $soldAt = $this->soldAt($hotel, $soldAt);

        try {
            return DB::transaction(function () use ($booking, $user, $amount, $soldAt, $hotel) {
                $this->bookings->lock($booking)->load('activeSale');
                $this->assertCanBePaid($booking);

                $amount ??= $booking->expected_value;
                if ($amount === null || (float) $amount <= 0) {
                    throw ValidationException::withMessages(['amount' => 'This booking has no price. Enter the amount received.']);
                }

                return Sale::create([
                    'hotel_id' => $booking->hotel_id,
                    'item' => $booking->item_name,
                    'category' => SaleCategory::ACTIVITIES,
                    'amount' => $amount,
                    'currency' => $booking->currency ?? $hotel->currency,
                    'sold_at' => $soldAt->utc(),
                    'source' => SaleSource::BOOKING,
                    'created_by_user_id' => $user->id,
                    'booking_id' => $booking->id,
                    'guest_id' => $booking->guest_id,
                    'stay_id' => $booking->stay_id,
                    'room_id' => $booking->stay ? RoomOccupancy::roomOf($booking->stay, $soldAt) : null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainRuleException('This booking was just paid by someone else.', 409);
        }
    }

    /**
     * Records part or all of what a reservation is worth, never more than what
     * is left. Its row is locked first, as every reservation edit does, so two
     * payments, or a payment and a change of value or status, are decided one
     * after the other. The payments are read after the lock, in a statement of
     * their own: one that was committed while waiting is counted.
     *
     * @throws DomainRuleException|ValidationException
     */
    public function payReservation(Reservation $reservation, User $user, mixed $amount = null, ?string $soldAt = null): Sale
    {
        $hotel = $reservation->hotel;
        $soldAt = $this->soldAt($hotel, $soldAt);

        return DB::transaction(function () use ($reservation, $user, $amount, $soldAt, $hotel) {
            $reservation = Reservation::withoutGlobalScope('hotel')
                ->where('hotel_id', $hotel->id)
                ->lockForUpdate()
                ->findOrFail($reservation->id);
            $reservation->loadPaidAmount();
            $currency = strtoupper($reservation->currency ?? $hotel->currency);
            $amount = $this->reservationAmount(ReservationBalance::for($reservation), $reservation->status, $currency, $amount);

            return Sale::create([
                'hotel_id' => $hotel->id,
                'item' => "Reservation {$reservation->reservation_id}",
                'category' => SaleCategory::ROOMS,
                'amount' => $amount,
                'currency' => $currency,
                'sold_at' => $soldAt->utc(),
                'source' => SaleSource::RESERVATION,
                'created_by_user_id' => $user->id,
                'reservation_id' => $reservation->id,
                'guest_id' => $reservation->primaryGuest()?->id,
            ]);
        });
    }

    /**
     * Cancels a sale entered by mistake. It stays in the list, counts
     * nowhere, and cannot be brought back.
     *
     * @throws DomainRuleException when it is already voided
     */
    public function void(Sale $sale, User $user, string $reason): Sale
    {
        return DB::transaction(function () use ($sale, $user, $reason) {
            $sale = Sale::withoutGlobalScope('hotel')->lockForUpdate()->findOrFail($sale->id);

            if ($sale->voided_at !== null) {
                throw new DomainRuleException('This sale is already voided.', 409);
            }

            $sale->forceFill([
                'voided_at' => now(),
                'voided_by_user_id' => $user->id,
                'void_reason' => $reason,
            ])->save();

            EventLogger::record($sale, 'voided', reason: $reason);

            return $sale;
        });
    }

    /**
     * Saves every row of a checked import file, or none (FR-014).
     *
     * @param  list<array<string, mixed>>  $rows  from SaleImportFile
     * @return array{added: int, matched_to_guests: int, already_imported: int}
     *
     * @throws DomainRuleException when something changed since the file was checked
     */
    public function import(Hotel $hotel, User $user, array $rows, int $alreadyImported): array
    {
        $now = now();
        $records = array_map(fn (array $row) => [
            'id' => (new Sale)->newUniqueId(),
            'hotel_id' => $hotel->id,
            ...$row,
            'source' => SaleSource::IMPORT->value,
            'created_by_user_id' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows);

        try {
            DB::transaction(function () use ($hotel, $records) {
                $this->lockBookings($hotel, array_filter(array_column($records, 'booking_id')));

                foreach (array_chunk($records, self::INSERT_CHUNK) as $chunk) {
                    Sale::insert($chunk);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainRuleException('Some of these sales were just added by someone else. Nothing was saved; upload the file again.', 409);
        }

        $summary = [
            'added' => count($records),
            'matched_to_guests' => count(array_filter(array_column($records, 'guest_id'))),
            'already_imported' => $alreadyImported,
        ];

        // One audit row and one usage event for the file, never one per sale.
        EventLogger::record($hotel, 'sales_imported', changes: $summary);

        if ($summary['added'] > 0) {
            $this->metering->safely(fn (MeteringService $metering) => $metering->recordForHotel(
                hotel: $hotel,
                feature: MeterFeature::SALE_ROWS_IMPORTED,
                quantity: $summary['added'],
                actorKind: ActorKind::IMPORT,
            ));
        }

        return $summary;
    }

    /**
     * Locked in id order, so two imports never wait for each other, and
     * checked again: a booking may have been paid or cancelled meanwhile.
     *
     * @param  array<int, string>  $ids
     */
    private function lockBookings(Hotel $hotel, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $bookings = Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotel->id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->load('activeSale');

        foreach ($bookings as $booking) {
            if (! $booking->canBePaid()) {
                throw new DomainRuleException("Booking {$booking->reference} was just paid or changed by someone else. Nothing was saved; upload the file again.", 409);
            }
        }
    }

    private function assertCanBePaid(Booking $booking): void
    {
        if ($why = $booking->paymentRefusal()) {
            throw new DomainRuleException("This booking cannot be paid: it is {$why}.", $booking->isPaid() ? 409 : 422);
        }
    }

    /**
     * The amount to record: the one given, or what is left.
     *
     * @throws DomainRuleException|ValidationException
     */
    private function reservationAmount(ReservationBalance $balance, ReservationStatus $status, string $currency, mixed $amount): mixed
    {
        if ($status === ReservationStatus::CANCELLED) {
            throw new DomainRuleException('This reservation cannot be paid: it is cancelled.', 422);
        }

        if (! $balance->canBePaid) {
            throw new DomainRuleException('Nothing is left to pay on this reservation.', 409);
        }

        if ($amount === null) {
            return $balance->left
                ?? throw ValidationException::withMessages(['amount' => 'This reservation has no value. Enter the amount received.']);
        }

        if ($balance->left !== null && ReservationBalance::cents($amount) > ReservationBalance::cents($balance->left)) {
            throw ValidationException::withMessages(['amount' => "Only {$balance->left} {$currency} is left to pay."]);
        }

        return $amount;
    }

    private function soldAt(Hotel $hotel, ?string $soldAt): CarbonImmutable
    {
        $at = $soldAt === null ? CarbonImmutable::now() : HotelTime::read($soldAt, $hotel->timezone);

        if ($at->isFuture()) {
            throw ValidationException::withMessages(['sold_at' => 'The time of sale cannot be in the future.']);
        }

        return $at;
    }

    /**
     * @return array{stay_id?: string, guest_id?: ?string, room_id?: ?string}
     */
    private function stayFields(Hotel $hotel, ?string $stayId, CarbonImmutable $soldAt): array
    {
        if ($stayId === null) {
            return [];
        }

        $stay = Stay::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->find($stayId);

        if ($stay === null || ! $stay->wasInHouseAt($soldAt)) {
            throw ValidationException::withMessages(['stay_id' => 'This guest was not staying at the hotel at the time of sale.']);
        }

        return [
            'stay_id' => $stay->id,
            'guest_id' => $stay->guest_id,
            'room_id' => RoomOccupancy::roomOf($stay, $soldAt),
        ];
    }
}
