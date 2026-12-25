<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\BookingEndCause;
use App\Enums\BookingOrigin;
use App\Enums\BookingStatus;
use App\Enums\BookingUpdateStatus;
use App\Enums\ChargeModel;
use App\Enums\EvidenceLevel;
use App\Enums\GuestSignal;
use App\Enums\PriceBasis;
use App\Enums\TaskStatus;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A commitment: a slot is held and the guest is expected.
 *
 * This is the event a recommendation is trying to cause. Whether money
 * follows — and when, and whether at all — is a separate fact recorded in the
 * list of sales. Never derive one from the other; see SaleService.
 */
class Booking extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'guest_id',
        'stay_id',
        'reservation_id',
        'activity_id',
        'recommendation_id',
        'reference',
        'item_name',
        'status',
        'scheduled_for',
        'pax',
        'charge_model',
        'expected_value',
        'currency',
        'origin',
        'channel',
        'created_by_user_id',
        'confirmed_at',
        'realised_at',
        'cancelled_at',
        'cancellation_reason',
        'evidence_level',
        'context',
        'notes',
    ];

    protected $casts = [
        'status' => BookingStatus::class,
        'charge_model' => ChargeModel::class,
        'origin' => BookingOrigin::class,
        'evidence_level' => EvidenceLevel::class,
        'scheduled_for' => 'datetime',
        // The hotel-local schedule. Not fillable: BookingService derives it
        // from scheduled_for in the hotel's timezone (forceFill).
        'scheduled_date' => 'date',
        'last_date' => 'date',
        'confirmed_at' => 'datetime',
        'realised_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'pax' => 'integer',
        'expected_value' => 'decimal:2',
        // How the value came about, and why the system cancelled the booking
        // (spec 046). Not fillable: only BookingService writes them.
        'unit_price' => 'decimal:2',
        'price_basis' => PriceBasis::class,
        'value_entered' => 'boolean',
        'cancellation_cause' => BookingEndCause::class,
        // Waiting for staff (spec 048). Not fillable, for the same reason.
        'approval_requested_at' => 'datetime',
        'auto_confirmed_at' => 'datetime',
        'approval_reminder_at' => 'datetime',
        'context' => 'array',
    ];

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return [
            'guest_id', 'stay_id', 'activity_id', 'recommendation_id',
            'item_name', 'status', 'scheduled_for', 'pax', 'charge_model',
            'expected_value', 'currency', 'origin', 'channel', 'confirmed_at',
            'realised_at', 'cancelled_at', 'cancellation_reason',
            'reservation_id', 'scheduled_date', 'scheduled_time', 'last_date', 'notes',
            'unit_price', 'price_basis', 'value_entered', 'cancellation_cause',
            'approval_requested_at',
        ];
    }

    /**
     * A status change is a lifecycle event, not a generic edit — surface it as
     * booking.confirmed / realised / no_show / cancelled so the audit trail
     * reads like what actually happened.
     */
    public function eventVerbFor(string $verb): string
    {
        if ($verb !== 'updated' || ! array_key_exists('status', $this->getChanges())) {
            return $verb;
        }

        return match ($this->status) {
            BookingStatus::PENDING => 'pending',
            BookingStatus::CONFIRMED => 'confirmed',
            BookingStatus::REALISED => 'realised',
            BookingStatus::NO_SHOW => 'no_show',
            BookingStatus::CANCELLED => 'cancelled',
        };
    }

    /**
     * Identifies the reminder of the booking at its current time, so a moved
     * booking gets a new one and the old one is known to be out of date
     * (spec 046, FR-023).
     */
    public function reminderKey(): string
    {
        return "booking:{$this->id}:{$this->scheduled_for?->getTimestamp()}";
    }

    /**
     * A concierge booking staff have not answered yet (spec 048). Pending
     * alone is not enough: the desk's own bookings start pending too.
     */
    public function isAwaitingApproval(): bool
    {
        return $this->status === BookingStatus::PENDING && $this->approval_requested_at !== null;
    }

    public function scopeAwaitingApproval(Builder $query): void
    {
        $query->where('status', BookingStatus::PENDING->value)->whereNotNull('approval_requested_at');
    }

    /**
     * Bookings whose last day is `$today` or later, and those with no date.
     */
    public function scopeNotOver(Builder $query, string $today): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('last_date')->orWhere('last_date', '>=', $today));
    }

    /**
     * What the guest was last told about it, or is about to be. The newest by
     * id, which is ordered by time; not latestOfMany(), because Postgres has
     * no max() for a uuid.
     */
    public function guestUpdate(): HasOne
    {
        return $this->hasOne(BookingUpdate::class)
            ->where('status', '!=', BookingUpdateStatus::SUPERSEDED->value)
            ->orderByDesc('id')
            ->limit(1);
    }

    /**
     * What BookingResource shows after a change.
     */
    public function loadForDisplay(): static
    {
        return $this->load(['guest', 'activity', 'guestUpdate', ...self::paymentRelation()])->loadExists('openCancellationRequest as cancellation_requested');
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function stay(): BelongsTo
    {
        return $this->belongsTo(Stay::class);
    }

    /**
     * The reservation the booking was made under. Set before arrival, when
     * there is no stay yet.
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(Recommendation::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The payment received for it, if any: one sale at most that is not
     * voided (spec 049). The booking is Paid exactly when this exists; nothing
     * on the booking itself says so.
     */
    public function activeSale(): HasOne
    {
        return $this->hasOne(Sale::class)->active();
    }

    /**
     * What to load for BookingResource to show whether it is paid: nothing
     * while sales are switched off (spec 049).
     *
     * @return list<string>
     */
    public static function paymentRelation(): array
    {
        return Features::enabled(Features::SALES) ? ['activeSale'] : [];
    }

    public function isPaid(): bool
    {
        return $this->activeSale !== null;
    }

    /**
     * Why it cannot be marked as paid, ending the sentence "it is ...", or
     * null when it can.
     */
    public function paymentRefusal(): ?string
    {
        return match (true) {
            $this->isPaid() => 'already paid',
            ! $this->charge_model->settles() => 'included in the guest\'s package',
            ! in_array($this->status, [BookingStatus::CONFIRMED, BookingStatus::REALISED, BookingStatus::NO_SHOW], true) => $this->status->value,
            default => null,
        };
    }

    public function canBePaid(): bool
    {
        return $this->paymentRefusal() === null;
    }

    /**
     * The guest's requests to cancel it, answered or not (SPEC-043).
     */
    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(Task::class)
            ->where('guest_signal', GuestSignal::CANCELLATION_REQUEST->value);
    }

    /**
     * The request still waiting for staff. At most one (unique index).
     */
    public function openCancellationRequest(): HasOne
    {
        return $this->hasOne(Task::class)
            ->where('guest_signal', GuestSignal::CANCELLATION_REQUEST->value)
            ->whereIn('status', [TaskStatus::PENDING->value, TaskStatus::IN_PROGRESS->value]);
    }

    /**
     * The recommendation outcome this booking was credited to, if any. Used
     * by the matcher to skip bookings that are already spoken for, so no
     * booking is ever counted for two recommendations.
     */
    public function outcomeLink(): HasOne
    {
        return $this->hasOne(RecommendationOutcome::class);
    }

    public function eventLogName(): ?string
    {
        return $this->item_name;
    }

    /**
     * A cancellation reason can be the guest's own request, or the AI's
     * wording (spec 050, FR-019).
     *
     * @return list<string>
     */
    public function eventHiddenFields(): array
    {
        return ['cancellation_reason'];
    }
}
