<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\DeliveryChannel;
use App\Enums\EvidenceLevel;
use App\Enums\RecommendationSource;
use App\Enums\RecommendationStatus;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Recommendation extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'reservation_id',
        'activity_id',
        'hotel_id',
        'reason',
        'predicted_confidence',
        'guest_confidence',
        'priority',
        'status',
        'recommended_at',
        'accepted_at',
        'rejected_at',
        'dismissed_at',
        'evidence_level',
        'evidence_sources',
        'source',
    ];

    protected $casts = [
        'predicted_confidence' => 'decimal:2',
        'guest_confidence' => 'decimal:2',
        'priority' => 'integer',
        'status' => RecommendationStatus::class,
        'recommended_at' => 'datetime',
        'accepted_at' => 'datetime',
        'rejected_at' => 'datetime',
        'dismissed_at' => 'datetime',
        'evidence_level' => EvidenceLevel::class,
        'evidence_sources' => 'array',
        // Written only by RecommendationDeliveryService; deliberately not
        // fillable, so no client can claim a delivery that did not happen.
        'delivered_at' => 'datetime',
        'delivery_channel' => DeliveryChannel::class,
        'source' => RecommendationSource::class,
        // Written only by RecommendationApprovalService; deliberately not
        // fillable, so no edit can approve a recommendation.
        'reviewed_at' => 'datetime',
    ];

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return [
            'reservation_id', 'activity_id', 'reason', 'predicted_confidence',
            'guest_confidence', 'priority', 'status', 'recommended_at',
            'delivered_at', 'delivery_channel',
            'accepted_at', 'rejected_at', 'dismissed_at', 'evidence_level',
            'source', 'reviewed_by_user_id', 'reviewed_at', 'review_reason',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /**
     * The approver who approved or rejected it.
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * What the Concierge may offer: approved, never offered, never staged by
     * a pitch, and its activity still on the menu.
     */
    public function scopeOfferable(Builder $query): Builder
    {
        return $query
            ->where('status', RecommendationStatus::APPROVED->value)
            ->whereNull('delivered_at')
            ->whereNull('pitch_decision_id')
            ->whereHas('activity', fn (Builder $activity) => $activity->where('is_active', true));
    }

    public function isOfferable(): bool
    {
        return $this->status === RecommendationStatus::APPROVED
            && $this->delivered_at === null
            && $this->pitch_decision_id === null
            && (bool) $this->activity?->is_active;
    }

    public function outcomes(): HasMany
    {
        return $this->hasMany(RecommendationOutcome::class);
    }

    /**
     * One live outcome per recommendation — it is upserted as the state
     * advances rather than appended to; the change history is in event_log.
     */
    public function outcome(): HasOne
    {
        return $this->hasOne(RecommendationOutcome::class);
    }

    /**
     * The commitments this recommendation produced. A booking here is the
     * conversion — not a payment.
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * @return list<string>
     */
    public function eventHiddenFields(): array
    {
        return ['reason'];
    }
}
