<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A plan's priced terms at one time (spec 034): currency, included credits,
 * the credit-rate set and, since spec 045, one monthly price for the whole
 * account; since spec 044 also the AI features it includes, its hotel limit
 * and its room limit per hotel (null = none). Frozen once published.
 */
class PlanVersion extends Model
{
    use Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'plan_id', 'version', 'currency', 'billing_interval', 'included_credits',
        'credit_rate_set_id', 'price_minor', 'published_at', 'ai_features', 'max_hotels', 'max_rooms_per_hotel',
    ];

    protected $casts = [
        'version' => 'integer',
        'billing_interval' => BillingInterval::class,
        'included_credits' => 'integer',
        'price_minor' => 'integer',
        'published_at' => 'datetime',
        'ai_features' => 'array',
        'max_hotels' => 'integer',
        'max_rooms_per_hotel' => 'integer',
    ];

    protected function isFrozen(): bool
    {
        return $this->getOriginal('published_at') !== null;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    public function creditRateSet(): BelongsTo
    {
        return $this->belongsTo(CreditRateSet::class);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    public function eventLogName(): ?string
    {
        return trim("{$this->plan?->name} v{$this->version}");
    }
}
