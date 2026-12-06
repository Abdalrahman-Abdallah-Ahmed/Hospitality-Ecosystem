<?php

namespace App\Models;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentAttemptTrigger;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One gateway checkout or charge of an order (spec 036). Its id goes to the
 * provider as the attempt reference, so an event that arrives before the
 * provider's answer was saved still finds it. Written only by
 * App\Services\Billing\PaymentAttempts; never deleted.
 */
class PaymentAttempt extends Model
{
    use Filterable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_group_id', 'order_id', 'provider', 'trigger', 'status', 'provider_session_id',
        'failure_reason', 'started_by', 'completed_at',
    ];

    protected $casts = [
        'trigger' => PaymentAttemptTrigger::class,
        'status' => PaymentAttemptStatus::class,
        'completed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
