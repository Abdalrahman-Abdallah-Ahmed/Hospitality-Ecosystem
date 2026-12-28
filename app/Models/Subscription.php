<?php

namespace App\Models;

use App\Enums\AiFeature;
use App\Enums\SubscriptionState;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account's subscription (spec 034): one per account, from the moment the
 * account exists.
 *
 * Nothing here is fillable. Only App\Services\Billing\Subscriptions,
 * PlanChanges and SubscriptionPayments write it, through forceFill(), each in
 * a transaction holding the row lock and writing one audit event.
 */
class Subscription extends Model
{
    use Filterable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [];

    protected $casts = [
        'state' => SubscriptionState::class,
        'terms' => 'array',
        'pending_terms' => 'array',
        'trial_reminders_sent' => 'array',
        'has_custom_terms' => 'boolean',
        'cancel_at_period_end' => 'boolean',
        'trial_credit_allowance' => 'integer',
        'trial_hotel_limit' => 'integer',
        'trial_room_limit' => 'integer',
        'trial_ends_at' => 'datetime',
        'period_anchor_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'expired_at' => 'datetime',
        'grace_started_at' => 'datetime',
        'grace_ends_at' => 'datetime',
        'billing_suspended_at' => 'datetime',
        'billing_suspension_ends_at' => 'datetime',
        'billing_notices_sent' => 'array',
    ];

    /** What every subscription response shows. */
    public const DETAIL = ['planVersion.plan', 'pendingPlanVersion.plan', 'scheduledPlanVersion.plan', 'currentPeriod', 'pendingOrder'];

    protected $attributes = [
        'trial_reminders_sent' => '[]',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(HotelGroup::class, 'hotel_group_id');
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    public function pendingPlanVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'pending_plan_version_id');
    }

    public function scheduledPlanVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'scheduled_plan_version_id');
    }

    public function currentPeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class, 'current_period_id');
    }

    public function pendingOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'pending_order_id');
    }

    public function periods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class)->orderBy('starts_at');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Its overdue orders (spec 036): Order::scopeOverdue(), the one definition. */
    public function overdueOrders(): HasMany
    {
        return $this->orders()->overdue();
    }

    public function hasOverdueOrders(): bool
    {
        return $this->overdueOrders()->exists();
    }

    public function oldestOverdueOrder(): ?Order
    {
        return $this->overdueOrders()->orderBy('orders.due_at')->first();
    }

    /**
     * What is overdue, per currency, and since when, in one query (spec 036).
     *
     * @return array{overdue: list<array{currency: string, total_minor: int, orders: int}>, oldest_due_at: ?string}
     */
    public function overdueSummary(): array
    {
        $rows = $this->overdueOrders()->overdueTotals()->toBase()->get();

        return ['overdue' => Order::formatOverdueTotals($rows), 'oldest_due_at' => $rows->min('oldest_due_at')];
    }

    /** @return list<array{currency: string, total_minor: int, orders: int}> */
    public function overdueTotals(): array
    {
        return $this->overdueSummary()['overdue'];
    }

    /** Subscriptions whose account can read but not write, and runs no AI. */
    public function scopeReadOnly(Builder $query): Builder
    {
        return $query->whereIn('state', SubscriptionState::readOnly());
    }

    /**
     * The AI features the account may use (spec 044): every one on a trial or
     * on terms copied before features existed, otherwise what its terms list.
     *
     * @return list<string>
     */
    public function aiFeatures(): array
    {
        if ($this->state === SubscriptionState::TRIAL || ! is_array($this->terms['ai_features'] ?? null)) {
            return AiFeature::values();
        }

        return $this->terms['ai_features'];
    }

    public function includesAiFeature(AiFeature $feature): bool
    {
        return in_array($feature->value, $this->aiFeatures(), true);
    }

    /** The account's hotel limit (spec 044): the trial's own, else its terms'; null = none. */
    public function maxHotels(): ?int
    {
        return $this->state === SubscriptionState::TRIAL ? $this->trial_hotel_limit : ($this->terms['max_hotels'] ?? null);
    }

    /** The room limit of each hotel (spec 044, per hotel since spec 045); null = none. */
    public function maxRoomsPerHotel(): ?int
    {
        return $this->state === SubscriptionState::TRIAL ? $this->trial_room_limit : ($this->terms['max_rooms_per_hotel'] ?? null);
    }

    public function daysRemainingInTrial(): ?int
    {
        if ($this->state !== SubscriptionState::TRIAL || ! $this->trial_ends_at) {
            return null;
        }

        return max(0, (int) ceil(now()->diffInSeconds($this->trial_ends_at, false) / 86400));
    }

    /** Its account's name, a deleted account's included. */
    public function eventLogName(): ?string
    {
        return $this->account()->withTrashed()->value('name');
    }
}
