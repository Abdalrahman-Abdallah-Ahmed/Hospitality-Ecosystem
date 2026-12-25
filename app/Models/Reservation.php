<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Enums\StayStatus;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use App\Support\Bookings\AffectedBookings;
use App\Support\Features;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Reservation extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents, SoftDeletes;

    /**
     * Notes from the last edit about rooms taken off its lines (spec 020:
     * un-cancelling when a room was given away meanwhile). Not stored.
     *
     * @var list<string>
     */
    public array $roomWarnings = [];

    /**
     * What the last change did to its activity bookings (spec 046), or null
     * when it did not concern them. Not stored.
     */
    public ?AffectedBookings $activityBookings = null;

    /**
     * Adds to what the last change did: one request may change the dates and
     * check the guest out.
     */
    public function noteActivityBookings(AffectedBookings $affected): void
    {
        $this->activityBookings = $this->activityBookings?->merge($affected) ?? $affected;
    }

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'guest_id',
        'reservation_id',
        'arrival_date',
        'departure_date',
        'status',
        'adults',
        'children',
        'children_ages',
        'source',
        'special_requests',
        'reservation_value',
        'currency',
    ];

    protected $casts = [
        'arrival_date' => 'date',
        'departure_date' => 'date',
        'status' => ReservationStatus::class,
        'reservation_value' => 'decimal:2',
        'adults' => 'integer',
        'children' => 'integer',
        'children_ages' => 'array',
        // Written only by NoShowService (SPEC-012); deliberately not fillable.
        'status_before_no_show' => ReservationStatus::class,
    ];

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return [
            'guest_id', 'arrival_date', 'departure_date', 'status',
            'adults', 'children', 'children_ages', 'source', 'special_requests',
            'reservation_value', 'currency', 'status_before_no_show',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function reservationGuests(): HasMany
    {
        return $this->hasMany(ReservationGuest::class)->orderByDesc('is_primary')->orderBy('created_at')->orderBy('id');
    }

    public function guests(): HasManyThrough
    {
        return $this->hasManyThrough(Guest::class, ReservationGuest::class, 'reservation_id', 'id', 'id', 'guest_id')
            ->whereNull('reservation_guests.deleted_at');
    }

    /**
     * The guest marked primary in the guest list, falling back to the
     * `guest_id` pointer when the list has none. The voucher prints, speaks
     * to and emails this guest (SPEC-013).
     */
    public function primaryGuest(): ?Guest
    {
        $this->loadMissing(['reservationGuests.guest', 'guest']);

        return $this->reservationGuests->firstWhere('is_primary', true)?->guest ?? $this->guest;
    }

    /**
     * Every booked room unit, cancelled ones included (history). Ordered so
     * the "first" line is stable: see primaryRoomId().
     */
    public function reservationRooms(): HasMany
    {
        return $this->hasMany(ReservationRoom::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Current or upcoming: checked in (whatever the planned departure date),
     * or pending/confirmed and not departed yet in the hotel's time zone. The Concierge files service, maintenance and
     * room-change requests only for an active reservation (SPEC-007 R6); a
     * guest recognised by a past stay gets information and escalation only.
     */
    public function isActive(): bool
    {
        // In the house is current, even past the planned departure date (a
        // late checkout, or a stay extended at the desk).
        if ($this->status === ReservationStatus::CHECKED_IN) {
            return true;
        }

        if (! in_array($this->status, [ReservationStatus::PENDING, ReservationStatus::CONFIRMED], true)) {
            return false;
        }

        $hotel = $this->relationLoaded('hotel')
            ? $this->hotel
            : Hotel::withoutGlobalScopes()->find($this->hotel_id);

        return $this->departure_date->toDateString() >= now($hotel?->timezone ?? config('app.timezone'))->toDateString();
    }

    /**
     * The guest's current or upcoming reservation at the hotel: checked in
     * first, then the soonest arrival. Sender recognition ranks reservations
     * by date without looking at status, so the one it picked can be a
     * cancelled or checked-out one while another is still live.
     */
    public static function activeFor(Hotel $hotel, Guest $guest): ?self
    {
        $today = now($hotel->timezone ?? config('app.timezone'))->toDateString();

        return static::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotel->id)
            ->where('guest_id', $guest->id)
            // Checked in counts whatever the planned departure date, like isActive().
            ->where(fn ($query) => $query->where('status', ReservationStatus::CHECKED_IN->value)
                ->orWhere(fn ($query) => $query
                    ->whereIn('status', [ReservationStatus::PENDING->value, ReservationStatus::CONFIRMED->value])
                    ->whereDate('departure_date', '>=', $today)))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ReservationStatus::CHECKED_IN->value])
            ->orderBy('arrival_date')
            ->orderBy('id')
            ->first();
    }

    /**
     * The room of the first live line that has one. The Concierge's guest
     * requests fall back to it when the guest is not in the house yet.
     */
    public function primaryRoomId(): ?string
    {
        return $this->reservationRooms()
            ->active()
            ->whereNotNull('room_id')
            ->value('room_id');
    }

    /**
     * The rooms as the AI tools present them: every line with its type, room
     * number (null while unassigned), status and its stay's status (null for a
     * legacy line without one), plus a per-type summary of the live ones
     * ("2 × Deluxe"). Reads the loaded lines when present; callers that load
     * them should load `reservationRooms.stay` too.
     *
     * @return array{rooms: array<int, array{room_type: ?string, room_number: ?string, status: string, stay_status: ?string}>, room_summary: array<int, string>}
     */
    public function roomsForAi(): array
    {
        $lines = $this->relationLoaded('reservationRooms')
            ? $this->reservationRooms
            : $this->reservationRooms()->with(['roomType', 'room', 'stay'])->get();

        return [
            'rooms' => $lines->map(fn (ReservationRoom $line) => [
                'room_type' => $line->roomType?->name,
                'room_number' => $line->room?->room_number,
                'status' => $line->status->value,
                'stay_status' => $line->stay?->status?->value,
            ])->values()->all(),
            'room_summary' => $lines
                ->reject(fn (ReservationRoom $line) => $line->status === ReservationRoomStatus::CANCELLED)
                ->groupBy(fn (ReservationRoom $line) => $line->roomType?->name)
                ->map(fn ($group, $name) => "{$group->count()} × {$name}")
                ->values()
                ->all(),
        ];
    }

    /**
     * The sales that paid it, newest first, voided ones included (spec 051).
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Sale::class)->orderByDesc('sold_at')->orderByDesc('id');
    }

    /**
     * Loads `paid_amount`: what the payments that are not voided cover, in the
     * reservation's currency.
     */
    public function loadPaidAmount(): static
    {
        return $this->loadSum(self::paidAmount(), 'covered_amount');
    }

    /**
     * For an API answer: the balance is shown only while sales are on, read
     * with one subquery however many reservations there are.
     */
    public function scopeWithBalance(Builder $query): void
    {
        if (Features::enabled(Features::SALES)) {
            $query->withSum(self::paidAmount(), 'covered_amount');
        }
    }

    public function loadBalance(): static
    {
        return Features::enabled(Features::SALES) ? $this->loadPaidAmount() : $this;
    }

    /**
     * @return array<string, Closure>
     */
    private static function paidAmount(): array
    {
        return ['payments as paid_amount' => fn (Builder $payments) => $payments->active()];
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(Recommendation::class);
    }

    /**
     * One stay per line (SPEC-023), cancelled ones included (history).
     */
    public function stays(): HasMany
    {
        return $this->hasMany(Stay::class);
    }

    /**
     * The reservation's primary stay: its earliest non-cancelled one. Kept for
     * the callers that ask about the guest rather than a room — pitching,
     * booking and outcome attribution, contact timestamps — for which any
     * live stay of the reservation is the right answer.
     */
    public function stay(): HasOne
    {
        // Ordered rather than ofMany(): Postgres has no min() for uuid, and a
        // HasOne keeps the first row of its ordered query, eager-loaded or not.
        return $this->hasOne(Stay::class)
            ->where('status', '!=', StayStatus::CANCELLED->value)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', ReservationStatus::CONFIRMED);
    }

    public function scopeUpcoming($query)
    {
        return $query->whereDate('arrival_date', '>=', now()->toDateString());
    }

    public function eventLogName(): ?string
    {
        return $this->reservation_id;
    }
}
