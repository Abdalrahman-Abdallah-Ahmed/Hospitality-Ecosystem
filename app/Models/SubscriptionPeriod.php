<?php

namespace App\Models;

use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billing period (spec 034). The first is the activation; each later one
 * is a renewal. Frozen once written, except for linking its order.
 */
class SubscriptionPeriod extends Model
{
    use Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'subscription_id', 'starts_at', 'ends_at', 'plan_version_id', 'terms', 'included_credits', 'order_id',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'terms' => 'array',
        'included_credits' => 'integer',
    ];

    protected function writableWhenFrozen(): array
    {
        return ['order_id'];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
