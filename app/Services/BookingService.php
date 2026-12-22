<?php

namespace App\Services;

use App\Enums\ActorKind;
use App\Enums\AttributionMethod;
use App\Enums\BookingConfirmationMode;
use App\Enums\BookingEndCause;
use App\Enums\BookingOrigin;
use App\Enums\BookingStatus;
use App\Enums\BookingUpdateKind;
use App\Enums\CancellationResolution;
use App\Enums\ChargeModel;
use App\Enums\DeliveryChannel;
use App\Enums\MeterFeature;
use App\Enums\OutcomeType;
use App\Enums\PriceBasis;
use App\Enums\ReservationStatus;
use App\Enums\TaskStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Models\Stay;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Bookings\BookingUpdates;
use App\Services\Metering\MeteringService;
use App\Support\Audit\EventLogger;
use App\Support\Bookings\BookingReference;
use App\Support\Settings\HotelSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The only sanctioned way to create or move a booking.
 *
 * The rule this service exists to protect: **booking status and settlement are
 * independent, in both directions.** A booking can be REALISED with no
 * transaction (an all-inclusive guest pays nothing), and a transaction can
 * exist with no booking (a walk-up sale). Neither is ever derived from the
 * other, and no method here goes looking for money to decide a status.
 *
 * Everything that writes a booking locks in one order: the reservation, the
 * activity, the booking, the guest's cancellation request (spec 046), then
 * what the guest is told about it (BookingUpdates, spec 048).
 */
class BookingService
{
    /**
     * The most `bookings.expected_value`, a decimal(12, 2), can hold.
     */
    private const MAX_VALUE = 9_999_999_999.99;

    /** Staff are reminded of a booking waiting for them after this long at the latest. */
    private const REMINDER_HOURS = 6;

    /**
     * Bookings arrive through AI paths — CreateBookingTool in the concierge
     * agent, and the recommendation flow — so this reads like an AI feature
     * and will one day be a tempting thing to put behind a quota or a plan
     * entitlement. It is not one. A booking is an operational commitment: a
     * table held, a guest expected, staff scheduled. Gate the suggestion,
     * never the commitment.
     *
     * The failure that rule prevents: a card expires on Friday, the account
     * suspends, booking creation is gated. Guests keep booking dinner over
     * WhatsApp and the records do not save. Saturday evening the outlet has
     * no covers list and thirty guests arrive expecting tables. Nobody
     * connects it to billing, because nothing in the restaurant's world
     * mentions billing.
     *
     * No enforcement layer exists yet (Phase 2 v2.0 defers WP-9), which is
     * exactly why this is written down here rather than left in a plan.
     */
    public function create(array $data): Booking
    {
        $override = (bool) ($data['capacity_override'] ?? false);
        // The reservation import records legacy bookings as they were: no date
        // or availability check, no AI-retry folding, and no recommendation
        // credit or metering, since a historical booking is not new demand.
        $fromImport = (bool) ($data['from_import'] ?? false);
        // Only staff may book a start that has just passed.
        $allowLateStart = (bool) ($data['allow_late_start'] ?? false);
        // A guest booking in chat: the hotel's setting decides whether it is
        // confirmed at once or waits for staff (spec 048), never the model.
        $fromConcierge = (bool) ($data['from_concierge'] ?? false);
        $hotel = Hotel::findOrFail($data['hotel_id']);
        $activity = $this->activity($hotel, $data['activity_id'] ?? null);
        $schedule = $this->schedule($hotel, $activity, $data['scheduled_for'] ?? null, $data['scheduled_date'] ?? null);

        unset($data['capacity_override'], $data['from_import'], $data['allow_late_start'], $data['from_concierge'], $data['scheduled_for'], $data['scheduled_date'], $data['scheduled_time'], $data['last_date']);
        $this->requireParty((int) ($data['pax'] ?? 1));

        $booking = DB::transaction(function () use ($data, $hotel, $activity, $schedule, $override, $fromImport, $allowLateStart, $fromConcierge) {
            $overridden = null;

            if (! $fromImport) {
                $this->requireOpenReservation($data['reservation_id'] ?? null);

                if ($activity) {
                    $this->requireDate($activity, $schedule);
                    $this->availability()->lock([$activity->id]);
                }

                if ($existing = $this->repeatedAiBooking($data, $activity, $schedule, $fromConcierge)) {
                    return $existing;
                }

                if ($activity) {
                    $overridden = $this->availability()->assertBookable(
                        $activity, $schedule['scheduled_date'], $schedule['scheduled_time'], (int) ($data['pax'] ?? 1),
                        override: $override, allowLateStart: $allowLateStart,
                    );
                }
            }

            $booking = new Booking([
                ...$data,
                'reference' => $data['reference'] ?? BookingReference::generate(),
                'status' => $data['status'] ?? BookingStatus::PENDING->value,
            ]);
            $booking->forceFill([
                ...$schedule,
                ...$this->initialValue($hotel, $activity, $data),
                ...($fromConcierge ? $this->confirmationMode($hotel, $activity, $schedule) : []),
            ])->save();

            if ($booking->auto_confirmed_at !== null) {
                EventLogger::record($booking, 'auto_confirmed');
            }

            if ($overridden) {
                EventLogger::record($booking, 'capacity_overridden', changes: $overridden);
            }

            return $booking;
        });

        // A retried AI booking returns the one already recorded: it was
        // credited and counted the first time.
        if (! $booking->wasRecentlyCreated || $fromImport) {
            return $booking;
        }

        $this->creditRecommendation($booking);

        // Metered for reporting only. Nothing bills on it and nothing gates on
        // it — it accumulates so that the eventual "volume or bookings?"
        // pricing decision is made against real data rather than a guess.
        $this->meter($booking, MeterFeature::BOOKINGS_CREATED);

        if ($fromConcierge) {
            // The booking is made whether or not staff could be told.
            rescue(fn () => app(CreationNotificationService::class)->conciergeBookingCreated($booking));
        }

        return $booking;
    }

    /**
     * Whether a guest's own booking is confirmed or waits for staff. The
     * places of a free-text booking cannot be checked, so it always waits.
     *
     * @param  array{scheduled_for: ?CarbonImmutable, scheduled_date: ?string}  $schedule
     * @return array<string, mixed>
     */
    private function confirmationMode(Hotel $hotel, ?Activity $activity, array $schedule): array
    {
        $now = CarbonImmutable::now();

        if ($activity && HotelSettings::for($hotel)->get('bookings.confirmation_mode') === BookingConfirmationMode::INSTANT->value) {
            return ['status' => BookingStatus::CONFIRMED, 'confirmed_at' => $now, 'auto_confirmed_at' => $now];
        }

        return [
            'status' => BookingStatus::PENDING,
            'approval_requested_at' => $now,
            'approval_reminder_at' => $this->reminderAt($now, $schedule, $hotel),
        ];
    }

    /**
     * When staff are reminded of a booking they have not answered: after 6
     * hours, or halfway to its start when that is sooner. A date with no time
     * starts at midnight, hotel time.
     *
     * @param  array{scheduled_for: mixed, scheduled_date: ?string}  $schedule
     */
    private function reminderAt(CarbonImmutable $requestedAt, array $schedule, Hotel $hotel): CarbonImmutable
    {
        $latest = $requestedAt->addHours(self::REMINDER_HOURS);
        $start = match (true) {
            $schedule['scheduled_for'] !== null => CarbonImmutable::instance($schedule['scheduled_for']),
            $schedule['scheduled_date'] !== null => CarbonImmutable::parse($schedule['scheduled_date'], $hotel->timezone ?: 'UTC'),
            default => null,
        };

        if ($start === null || $start->lessThanOrEqualTo($requestedAt)) {
            return $latest;
        }

        return $latest->min($requestedAt->addSeconds((int) ($requestedAt->diffInSeconds($start) / 2)));
    }

    /**
     * Take a waiting booking's one reminder, if it is due and nobody has:
     * true at most once per booking.
     */
    public function claimApprovalReminder(Booking $booking): bool
    {
        return Booking::withoutGlobalScope('hotel')
            ->whereKey($booking->id)
            ->awaitingApproval()
            ->where('approval_reminder_at', '<=', now())
            ->toBase()
            ->update(['approval_reminder_at' => null]) === 1;
    }

    /**
     * Change a live booking's activity, date, time, party, notes or links
     * (SPEC-043). The guest, recommendation, origin, reference and status are
     * never changed here.
     *
     * Availability is re-checked only when what the booking holds changes —
     * activity, date, time or party — and the booking's own places never
     * count against it. A booking whose date is left alone can have its party
     * corrected even once the date has passed.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws RuntimeException when the booking is no longer live
     */
    public function update(Booking $booking, array $data): Booking
    {
        $override = (bool) ($data['capacity_override'] ?? false);
        $hotel = Hotel::findOrFail($booking->hotel_id);
        $data = $this->resolveLinks($booking, $data);

        return DB::transaction(function () use ($booking, $data, $override, $hotel) {
            if (array_key_exists('reservation_id', $data) && $data['reservation_id'] !== $booking->reservation_id) {
                $this->requireOpenReservation($data['reservation_id']);
            }

            $activityId = array_key_exists('activity_id', $data) ? $data['activity_id'] : $booking->activity_id;
            $this->availability()->lock([$booking->activity_id, $activityId]);

            $this->lock($booking);

            if (! $booking->status->isEditable()) {
                throw new RuntimeException("A {$booking->status->value} booking can no longer be changed.");
            }

            $activity = $this->activity($hotel, $activityId);
            $activityChanged = $activityId !== $booking->activity_id;
            $dateChanged = array_key_exists('scheduled_for', $data) || array_key_exists('scheduled_date', $data);

            if (array_key_exists('item_name', $data) && $activity) {
                throw new RuntimeException('Only a booking outside the activity catalogue can be renamed.');
            }

            $before = BookingUpdates::scheduleOf($booking);
            $current = $this->currentSchedule($booking, $activity);
            $schedule = $dateChanged
                ? $this->schedule($hotel, $activity, $data['scheduled_for'] ?? null, $data['scheduled_date'] ?? null)
                : $current;
            // A form sending the same time back is not moving the booking.
            $moved = $activityChanged
                || $schedule['scheduled_date'] !== $current['scheduled_date']
                || $schedule['scheduled_time'] !== $current['scheduled_time'];

            $pax = (int) ($data['pax'] ?? $booking->pax);
            $this->requireParty($pax);
            // A smaller party only frees places, so it is never refused —
            // even after the activity closed or changed its hours.
            $holdsMore = $activityChanged || $dateChanged || $pax > (int) $booking->pax;
            $overridden = null;

            // A catalogue booking with no date yet (taken before dates were
            // recorded) must be given one before anything else changes.
            if ($activity && ($holdsMore || $schedule['scheduled_date'] === null)) {
                $this->requireDate($activity, $schedule);

                $overridden = $this->availability()->assertBookable(
                    $activity,
                    $schedule['scheduled_date'],
                    $schedule['scheduled_time'],
                    $pax,
                    ignoreBookingId: $booking->id,
                    override: $override,
                    checkPast: $moved,
                    allowLateStart: true,
                );
            }

            $booking->fill(array_intersect_key($data, array_flip(['activity_id', 'pax', 'notes', 'item_name', 'reservation_id', 'stay_id'])));
            $booking->forceFill([...$schedule, ...$this->editedValue($booking, $activity, $activityChanged, $data)]);

            // Not sent yet, so it follows the new start.
            if ($moved && $booking->approval_reminder_at !== null) {
                $booking->approval_reminder_at = $this->reminderAt($booking->approval_requested_at->toImmutable(), $schedule, $hotel);
            }

            if ($activityChanged && $activity) {
                $booking->item_name = $activity->name;
            }

            $booking->save();

            if ($overridden) {
                EventLogger::record($booking, 'capacity_overridden', changes: $overridden);
            }

            if ($moved) {
                app(BookingUpdates::class)->record($booking, BookingUpdateKind::MOVED, previousSchedule: $before);
            }

            // What the recommendation is credited with is what the booking
            // is worth now, not when it was made.
            if ($booking->wasChanged(['expected_value', 'currency'])) {
                app(RecommendationOutcomeService::class)->followBookingValue($booking);
            }

            return $booking;
        });
    }

    /**
     * How a new booking's value came about: the amount a person entered, or
     * the activity's price for the party. The price is kept on the booking,
     * so changing the activity later never changes it. A free-text booking
     * has no price of its own. How it is paid makes no difference: an
     * included activity is worth its full price too.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function initialValue(Hotel $hotel, ?Activity $activity, array $data): array
    {
        $typed = $data['expected_value'] ?? null;

        return [
            'unit_price' => $activity?->price,
            'price_basis' => $activity?->price_basis,
            'value_entered' => $typed !== null,
            'expected_value' => $this->value($typed, $activity?->price, $activity?->price_basis, (int) ($data['pax'] ?? 1)),
            // A calculated value is in the currency of the price it came from.
            'currency' => ($typed === null ? $activity?->currency : null) ?? $data['currency'] ?? $activity?->currency ?? $hotel->currency,
        ];
    }

    /**
     * A live booking's value after an edit (data-model.md, "Value rule").
     * `$booking` already carries the new party.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function editedValue(Booking $booking, ?Activity $activity, bool $activityChanged, array $data): array
    {
        $sent = array_key_exists('expected_value', $data);
        $typed = $data['expected_value'] ?? null;

        // Outside the catalogue there is no price, so the amount it had
        // stands until someone changes or clears it.
        if ($activity === null) {
            if (! $activityChanged && ! $sent) {
                return [];
            }

            $amount = $sent ? $typed : $booking->expected_value;

            return [
                'unit_price' => null,
                'price_basis' => null,
                'value_entered' => $amount !== null,
                'expected_value' => $this->value($amount, null, null, $booking->pax),
            ];
        }

        $repricedByParty = $booking->isDirty('pax') && ! $booking->value_entered;

        if (! $activityChanged && ! $sent && ! $repricedByParty) {
            return [];
        }

        // A booking made before prices were kept takes the activity's now.
        $ownPrice = ! $activityChanged && $booking->unit_price !== null;
        $price = $ownPrice ? $booking->unit_price : $activity->price;
        $basis = $ownPrice ? $booking->price_basis : $activity->price_basis;

        return [
            'unit_price' => $price,
            'price_basis' => $basis,
            'value_entered' => $typed !== null,
            'expected_value' => $this->value($typed, $price, $basis, $booking->pax),
            ...($activityChanged ? ['currency' => $activity->currency] : []),
        ];
    }

    private function value(mixed $entered, mixed $price, ?PriceBasis $basis, int $pax): ?float
    {
        $value = match (true) {
            $entered !== null => (float) $entered,
            $price === null => null,
            $basis === PriceBasis::PER_BOOKING => (float) $price,
            default => (float) $price * $pax,
        };

        if ($value !== null && $value > self::MAX_VALUE) {
            throw ValidationException::withMessages(['expected_value' => 'The value of this booking is too large to record.']);
        }

        return $value;
    }

    /**
     * The reservation and stay an edit asks for, checked before anything is
     * locked. Only a stay or a reservation actually given moves the booking
     * to a reservation; removing the stay alone keeps the one it has.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws DomainRuleException when the stay is not the reservation's, or the guest is not part of it
     */
    private function resolveLinks(Booking $booking, array $data): array
    {
        $stayId = array_key_exists('stay_id', $data) ? $data['stay_id'] : $booking->stay_id;

        if (array_key_exists('reservation_id', $data) || ($data['stay_id'] ?? null) !== null) {
            $data['reservation_id'] = $this->reservationFor($stayId, $data['reservation_id'] ?? null);
        }

        $reservationId = array_key_exists('reservation_id', $data) ? $data['reservation_id'] : $booking->reservation_id;

        // Sending the links it already has is not linking it again, so a
        // booking linked wrongly in the past can still be edited.
        if (($reservationId !== null && $reservationId !== $booking->reservation_id) || ($stayId !== null && $stayId !== $booking->stay_id)) {
            $this->requireGuestOn($booking->guest_id, $reservationId, $stayId);
        }

        return $data;
    }

    /**
     * A booking only belongs to a reservation its guest is part of: the
     * primary guest, a named companion, or the guest of one of its rooms.
     * Otherwise ending one guest's reservation would cancel another's plans.
     *
     * @throws DomainRuleException
     */
    private function requireGuestOn(string $guestId, ?string $reservationId, ?string $stayId): void
    {
        if ($reservationId === null && $stayId === null) {
            return;
        }

        $isOn = $reservationId === null
            ? Stay::withoutGlobalScope('hotel')->whereKey($stayId)->where('guest_id', $guestId)->exists()
            : Reservation::withoutGlobalScope('hotel')->whereKey($reservationId)
                ->where(fn (Builder $query) => $query
                    ->where('guest_id', $guestId)
                    ->orWhereHas('reservationGuests', fn (Builder $query) => $query->withoutGlobalScope('hotel')->where('guest_id', $guestId))
                    ->orWhereHas('stays', fn (Builder $query) => $query->withoutGlobalScope('hotel')->where('guest_id', $guestId)))
                ->exists();

        if (! $isOn) {
            throw new DomainRuleException('This guest is not part of the selected reservation.', 422);
        }
    }

    /**
     * Holds the reservation until the booking is saved, so one being
     * cancelled at the same moment either finds this booking or has already
     * ended and refuses it (spec 046, FR-033). Before any other lock.
     *
     * @throws DomainRuleException when the reservation has ended without the guest
     */
    private function requireOpenReservation(?string $reservationId): void
    {
        if ($reservationId === null) {
            return;
        }

        $status = Reservation::withoutGlobalScope('hotel')->whereKey($reservationId)->sharedLock()->first(['id', 'status'])?->status;

        $ended = match ($status) {
            null => 'no longer there',
            ReservationStatus::CANCELLED => 'cancelled',
            ReservationStatus::NO_SHOW => 'marked as a no-show',
            default => null,
        };

        if ($ended !== null) {
            throw new DomainRuleException("The selected reservation is {$ended}, so nothing can be booked on it.", 422);
        }
    }

    /**
     * The hotel-local schedule of a booking (research R4).
     *
     * A time is read by hotelTime(). A date alone books an activity that runs
     * all day. `scheduled_for` keeps the real instant, in UTC.
     *
     * @return array{scheduled_for: ?CarbonImmutable, scheduled_date: ?string, scheduled_time: ?string, last_date: ?string}
     */
    private function schedule(Hotel $hotel, ?Activity $activity, mixed $scheduledFor, ?string $scheduledDate): array
    {
        $timezone = $hotel->timezone ?: 'UTC';

        // A bare date is a date with no time, not midnight: the time check
        // then asks for one instead of calling 00:00 outside the hours.
        if (is_string($scheduledFor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($scheduledFor))) {
            [$scheduledFor, $scheduledDate] = [null, trim($scheduledFor)];
        }

        if ($scheduledFor !== null && $scheduledFor !== '') {
            $local = $this->hotelTime($scheduledFor, $timezone);

            return [
                'scheduled_for' => $local->utc(),
                'scheduled_date' => $local->toDateString(),
                'scheduled_time' => $local->format('H:i'),
                'last_date' => $this->availability()->lastDate($activity, $local->toDateString()),
            ];
        }

        if ($scheduledDate !== null && $scheduledDate !== '') {
            return [
                'scheduled_for' => null,
                'scheduled_date' => $scheduledDate,
                'scheduled_time' => null,
                'last_date' => $this->availability()->lastDate($activity, $scheduledDate),
            ];
        }

        return ['scheduled_for' => null, 'scheduled_date' => null, 'scheduled_time' => null, 'last_date' => null];
    }

    /**
     * A moment as the hotel sees it. With no offset it is the hotel's local
     * time — what a guest or the desk means by "17:30". With an offset, or as
     * a date object, it is an instant and is converted.
     */
    private function hotelTime(DateTimeInterface|string $value, string $timezone): CarbonImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->setTimezone($timezone),
            (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', trim($value)) => CarbonImmutable::parse($value)->setTimezone($timezone),
            default => CarbonImmutable::parse($value, $timezone),
        };
    }

    /**
     * The booking's schedule as saved, with its last date recomputed for the
     * activity it now belongs to.
     *
     * @return array{scheduled_for: mixed, scheduled_date: ?string, scheduled_time: ?string, last_date: ?string}
     */
    private function currentSchedule(Booking $booking, ?Activity $activity): array
    {
        $date = $booking->scheduled_date?->toDateString();

        return [
            'scheduled_for' => $booking->scheduled_for,
            'scheduled_date' => $date,
            'scheduled_time' => $booking->scheduled_time !== null ? substr($booking->scheduled_time, 0, 5) : null,
            'last_date' => $date !== null ? $this->availability()->lastDate($activity, $date) : null,
        ];
    }

    /**
     * A party of none or fewer would lower the booked load and let the
     * activity be oversold without an override, whichever path asked.
     */
    private function requireParty(int $pax): void
    {
        if ($pax < 1) {
            throw ValidationException::withMessages(['pax' => 'A booking is for at least one person.']);
        }
    }

    /**
     * A catalogue booking always holds a date: without one it would hold no
     * places, and the activity could be sold past its capacity.
     *
     * @param  array{scheduled_date: ?string}  $schedule
     */
    private function requireDate(Activity $activity, array $schedule): void
    {
        if ($schedule['scheduled_date'] === null) {
            throw ValidationException::withMessages(['scheduled_for' => "A date is required to book {$activity->name}."]);
        }
    }

    /**
     * The same booking an AI agent already made in the last ten minutes — a
     * retried message, not a second request (FR-017). Staff entering two
     * identical walk-ups get two bookings. Called under the activity lock, so
     * two retries racing each other see one another; a free-text booking has
     * no such lock, so there only one retry after another is recognised.
     *
     * @param  array<string, mixed>  $data
     * @param  array{scheduled_date: ?string, scheduled_time: ?string}  $schedule
     */
    private function repeatedAiBooking(array $data, ?Activity $activity, array $schedule, bool $fromConcierge): ?Booking
    {
        if (EventLogger::currentActorKind() !== ActorKind::AI_AGENT || empty($data['guest_id'])) {
            return null;
        }

        return Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $data['hotel_id'])
            ->where('guest_id', $data['guest_id'])
            // A null here means "none": where() turns it into IS NULL.
            ->where('activity_id', $activity?->id)
            ->when(! $activity, fn ($query) => $query->where('item_name', $data['item_name'] ?? null))
            ->where('scheduled_date', $schedule['scheduled_date'])
            ->where('scheduled_time', $schedule['scheduled_time'])
            ->where('pax', (int) ($data['pax'] ?? 1))
            // One the desk made was never confirmed or sent for approval by the
            // hotel's setting, so it is no answer to a guest booking in chat.
            ->when($fromConcierge, fn ($query) => $query->where(fn ($query) => $query
                ->whereNotNull('auto_confirmed_at')
                ->orWhereNotNull('approval_requested_at')))
            ->whereIn('status', BookingStatus::live())
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest()
            ->first();
    }

    /**
     * The hotel's activity, deleted ones included so the check can say it is
     * no longer offered. A hallucinated or cross-hotel id finds nothing.
     */
    private function activity(Hotel $hotel, ?string $activityId): ?Activity
    {
        if (! $activityId) {
            return null;
        }

        return Activity::withoutGlobalScope('hotel')->withTrashed()
            ->where('hotel_id', $hotel->id)
            ->find($activityId);
    }

    private function availability(): ActivityAvailabilityService
    {
        return app(ActivityAvailabilityService::class);
    }

    /**
     * Metering is resolved out of the container here rather than injected, so
     * that the many places already constructing a BookingService by hand do
     * not all have to change. It goes through safely(), so a metering failure
     * can never stop a booking being saved — a booking is an operational
     * commitment and outranks the count of it.
     */
    private function meter(Booking $booking, MeterFeature $feature): void
    {
        $metering = app(MeteringService::class);

        $metering->safely(function (MeteringService $m) use ($booking, $feature) {
            $booking->loadMissing('hotel');

            if ($booking->hotel) {
                $m->recordForHotel(
                    hotel: $booking->hotel,
                    feature: $feature,
                    source: $booking,
                    idempotencyKey: $feature->value.':'.$booking->getKey(),
                );
            }
        });
    }

    /**
     * A booking carrying a recommendation_id *is* the conversion, observed
     * directly — the strongest link in the system, needing no inference at
     * all. Recorded here so it happens whatever created the booking.
     *
     * It is also proof the guest was offered it, so delivery is stamped —
     * after the outcome, so the booking is not measured as instant. Through
     * rescue(): the booking is already saved and outranks the record of how
     * the offer reached the guest.
     */
    private function creditRecommendation(Booking $booking): void
    {
        $recommendation = $booking->recommendation()->withoutGlobalScope('hotel')->first();

        if (! $recommendation) {
            return;
        }

        app(RecommendationOutcomeService::class)->record(
            $recommendation,
            OutcomeType::BOOKED,
            AttributionMethod::DIRECT,
            $booking,
            ['channel' => $booking->channel, 'occurred_at' => $booking->created_at],
        );

        rescue(fn () => app(RecommendationDeliveryService::class)->markDelivered(
            $recommendation,
            DeliveryChannel::fromRecorded($booking->channel),
            $booking->created_at ?? Carbon::now(),
            EventLogger::currentActorKind(),
        ));
    }

    /**
     * The slot is held and the guest is expected.
     */
    public function confirm(Booking $booking): Booking
    {
        DB::transaction(function () use ($booking) {
            $moved = $this->moveTo($booking, BookingStatus::CONFIRMED, fn (Booking $booking) => [
                'confirmed_at' => $booking->confirmed_at ?? Carbon::now(),
            ]);

            if ($moved) {
                app(BookingUpdates::class)->record($booking, BookingUpdateKind::CONFIRMED);
            }
        });

        return $booking;
    }

    /**
     * The guest attended.
     *
     * Deliberately does not look for a transaction. On an INCLUDED booking
     * none will ever exist, and treating its absence as failure would report
     * an ideal outcome as a loss.
     *
     * `$at` as a string with no offset is the hotel's local time, like a
     * booking's own. It cannot be in the future or before the booking's day.
     *
     * @throws RuntimeException when the booking's day, or the time, has not come
     */
    public function realise(Booking $booking, CarbonInterface|string|null $at = null): Booking
    {
        $moved = $this->moveTo($booking, BookingStatus::REALISED, function (Booking $booking) use ($at) {
            $now = $this->requireDayReached($booking, 'attended');

            if ($at === null) {
                return ['realised_at' => Carbon::now()];
            }

            $at = $this->hotelTime($at, $now->getTimezone()->getName());

            if ($at->greaterThan($now)) {
                throw new RuntimeException('The attendance time cannot be in the future.');
            }

            if ($booking->scheduled_date !== null && $at->toDateString() < $booking->scheduled_date->toDateString()) {
                throw new RuntimeException("The attendance time cannot be before the booking's date, {$booking->scheduled_date->toDateString()}.");
            }

            return ['realised_at' => $at->setTimezone(config('app.timezone'))];
        });

        // Created counts intent; realised counts what actually happened. The
        // gap between them is the number worth watching.
        if ($moved) {
            $this->meter($booking, MeterFeature::BOOKINGS_REALISED);
        }

        return $booking;
    }

    /**
     * Confirmed, and the guest never came. Distinct from a cancellation: one
     * is a broken commitment, the other is one withdrawn in time. Different
     * operational responses, different signals.
     */
    public function markNoShow(Booking $booking): Booking
    {
        $this->moveTo($booking, BookingStatus::NO_SHOW, function (Booking $booking) {
            $this->requireDayReached($booking, 'a no-show');

            return ['realised_at' => null];
        });

        return $booking;
    }

    /**
     * What happened on the day can only be recorded once the day has come,
     * in hotel time. Returns the hotel's current time.
     *
     * @throws RuntimeException
     */
    private function requireDayReached(Booking $booking, string $as): CarbonImmutable
    {
        $now = $this->availability()->now(Hotel::findOrFail($booking->hotel_id));
        $date = $booking->scheduled_date?->toDateString();

        if ($date !== null && $date > $now->toDateString()) {
            throw new RuntimeException("This booking is for {$date}; it can be marked as {$as} from that day.");
        }

        return $now;
    }

    /**
     * Withdrawn before the date. A booking is never deleted — the history is
     * the point, same as the ledger. `$cause` is set when its reservation
     * ended and took the booking with it (ReservationBookings), which then
     * sends the guest one message for the whole `$updateBatchId`.
     *
     * `$reason` is for staff only; `$guestNote` is what the guest reads.
     */
    public function cancel(Booking $booking, string $reason, ?BookingEndCause $cause = null, ?string $guestNote = null, ?string $updateBatchId = null): Booking
    {
        DB::transaction(function () use ($booking, $reason, $cause, $guestNote, $updateBatchId) {
            $moved = $this->moveTo($booking, BookingStatus::CANCELLED, fn () => [
                'cancelled_at' => Carbon::now(),
                'cancellation_reason' => $reason,
                'cancellation_cause' => $cause,
            ]);

            $answersGuest = $this->closeCancellationRequest($booking);

            if ($moved) {
                app(BookingUpdates::class)->record($booking, match (true) {
                    $cause !== null => BookingUpdateKind::RESERVATION_ENDED,
                    $answersGuest => BookingUpdateKind::CANCELLED_ON_REQUEST,
                    // It waited for staff, and nobody ever confirmed it.
                    $booking->approval_requested_at !== null && $booking->confirmed_at === null => BookingUpdateKind::DECLINED,
                    default => BookingUpdateKind::CANCELLED,
                }, $guestNote, batchId: $updateBatchId);
            }
        });

        return $booking;
    }

    /**
     * However the booking came to be cancelled — from the request queue or
     * the status endpoint — the guest's open request to cancel it has been
     * answered yes (FR-026). Returns whether there was one.
     */
    private function closeCancellationRequest(Booking $booking): bool
    {
        $request = $booking->openCancellationRequest()->withoutGlobalScope('hotel')->first();

        $request?->forceFill([
            'status' => TaskStatus::COMPLETED,
            'resolution' => CancellationResolution::APPROVED,
            'resolved_by_user_id' => Auth::id(),
            'resolved_at' => now(),
        ])->save();

        return $request !== null;
    }

    /**
     * Attach a payment to the commitment it settles. Direct reference only —
     * there is no booking↔transaction inference in Phase 1, and the booking's
     * own status is untouched by this.
     */
    public function linkSettlement(Booking $booking, Transaction $transaction): Booking
    {
        if ($transaction->hotel_id !== $booking->hotel_id) {
            throw new RuntimeException('The transaction belongs to a different hotel.');
        }

        if ($booking->charge_model === ChargeModel::INCLUDED) {
            throw new RuntimeException('An included booking never settles; it cannot carry a payment.');
        }

        // The ledger is append-only, so this is a direct column write rather
        // than a model update — see Transaction's append-only guard.
        Transaction::withoutGlobalScope('hotel')
            ->whereKey($transaction->id)
            ->update(['booking_id' => $booking->id]);

        return $booking;
    }

    /**
     * Holds the booking until the surrounding transaction ends and brings
     * this instance up to date with the row. Take it before the guest's
     * cancellation request: the other way round, a direct cancel and an
     * answer to the request would deadlock.
     */
    public function lock(Booking $booking): Booking
    {
        $row = Booking::withoutGlobalScope('hotel')->lockForUpdate()->findOrFail($booking->id);

        return $booking->setRawAttributes($row->getAttributes(), sync: true);
    }

    /**
     * Apply a status change and return whether the status actually moved.
     *
     * Asking for the status the booking already has does nothing, so a
     * repeated click neither fails nor overwrites the original timestamp.
     *
     * Decided on the row as it is now, locked: whatever the caller loaded may
     * have been cancelled since (spec 046, FR-011). The caller's instance is
     * brought up to date.
     *
     * @param  callable(Booking): array<string, mixed>  $attributes
     *
     * @throws RuntimeException when the move is not allowed from here
     */
    private function moveTo(Booking $booking, BookingStatus $target, callable $attributes): bool
    {
        return DB::transaction(function () use ($booking, $target, $attributes) {
            $this->lock($booking);

            if ($booking->status === $target) {
                return false;
            }

            if (! in_array($target, $this->nextStatuses($booking->status), true)) {
                throw new RuntimeException("A {$booking->status->value} booking cannot be marked {$target->value}.");
            }

            // It no longer waits for anyone, so nobody is reminded of it.
            $booking->forceFill(['status' => $target, 'approval_reminder_at' => null, ...$attributes($booking)])->save();

            return true;
        });
    }

    /**
     * Forward only. An attended or withdrawn booking is history, and letting
     * a stale request move it back would rewrite it — or quietly resurrect a
     * commitment the guest withdrew. The one exit from NO_SHOW is REALISED: a
     * guest who turned up late did attend.
     *
     * @return array<int, BookingStatus>
     */
    private function nextStatuses(BookingStatus $from): array
    {
        return match ($from) {
            BookingStatus::PENDING => [BookingStatus::CONFIRMED, BookingStatus::REALISED, BookingStatus::NO_SHOW, BookingStatus::CANCELLED],
            BookingStatus::CONFIRMED => [BookingStatus::REALISED, BookingStatus::NO_SHOW, BookingStatus::CANCELLED],
            BookingStatus::NO_SHOW => [BookingStatus::REALISED],
            BookingStatus::REALISED, BookingStatus::CANCELLED => [],
        };
    }

    /**
     * A booking staff take on a guest's behalf: the desk endpoint and the
     * Admin AI (SPEC-055 R4). Every reference is checked against the hotel,
     * the reservation comes from the stay when only a stay is given, and the
     * origin is derived rather than taken on trust.
     *
     * @param  array<string, mixed>  $validated  as StoreBookingRequest validates it
     *
     * @throws DomainRuleException when a reference is not this hotel's, the stay is not the reservation's, or the guest is not part of it
     */
    public function takeStaffBooking(Hotel $hotel, User $by, array $validated, bool $capacityOverride = false): Booking
    {
        // exists:… only proves the row exists somewhere, not that it is ours.
        if ($invalid = invalidRelation($hotel, [
            'guests' => $validated['guest_id'],
            'activities' => $validated['activity_id'] ?? null,
            'stays' => $validated['stay_id'] ?? null,
            'reservations' => $validated['reservation_id'] ?? null,
        ])) {
            throw new DomainRuleException('The selected '.Str::singular($invalid).' does not belong to this hotel.', 422);
        }

        $reservationId = $this->reservationFor($validated['stay_id'] ?? null, $validated['reservation_id'] ?? null);
        $this->requireGuestOn($validated['guest_id'], $reservationId, $validated['stay_id'] ?? null);

        $activity = isset($validated['activity_id'])
            ? Activity::where('hotel_id', $hotel->id)->find($validated['activity_id'])
            : null;

        $recommendation = isset($validated['recommendation_id'])
            ? Recommendation::where('hotel_id', $hotel->id)->find($validated['recommendation_id'])
            : null;

        if (isset($validated['recommendation_id']) && ! $recommendation) {
            throw new DomainRuleException('The selected recommendation does not belong to this hotel.', 422);
        }

        return $this->create([
            'hotel_id' => $hotel->id,
            'guest_id' => $validated['guest_id'],
            'stay_id' => $validated['stay_id'] ?? null,
            'reservation_id' => $reservationId,
            'activity_id' => $activity?->id,
            'recommendation_id' => $recommendation?->id,
            'item_name' => $validated['item_name'] ?? $activity?->name,
            // Raw, so create() reads a time without an offset in the hotel's
            // timezone.
            'scheduled_for' => $validated['scheduled_for'] ?? null,
            'scheduled_date' => $validated['scheduled_date'] ?? null,
            'pax' => $validated['pax'] ?? 1,
            'notes' => $validated['notes'] ?? null,
            'charge_model' => $validated['charge_model'],
            // Only an amount staff entered; otherwise create() calculates it.
            'expected_value' => $validated['expected_value'] ?? null,
            'currency' => $validated['currency'] ?? null,
            // Derived, never taken from the request: a booking may only claim
            // recommendation origin when it actually carries the link.
            'origin' => $recommendation
                ? BookingOrigin::RECOMMENDATION->value
                : ($validated['origin'] ?? BookingOrigin::STAFF->value),
            'channel' => $validated['channel'] ?? 'desk',
            'created_by_user_id' => $by->id,
            'capacity_override' => $capacityOverride,
            'allow_late_start' => true,
        ]);
    }

    /**
     * The reservation a booking belongs to: the one given, or the stay's when
     * only a stay is given. Both ids are already proven to be this hotel's.
     *
     * @throws DomainRuleException when the stay belongs to another reservation
     */
    private function reservationFor(?string $stayId, ?string $reservationId): ?string
    {
        if ($stayId === null) {
            return $reservationId;
        }

        $stayReservationId = Stay::withoutGlobalScope('hotel')->whereKey($stayId)->value('reservation_id');

        if ($reservationId !== null && $stayReservationId !== $reservationId) {
            throw new DomainRuleException('The selected stay does not belong to the selected reservation.', 422);
        }

        return $stayReservationId;
    }
}
