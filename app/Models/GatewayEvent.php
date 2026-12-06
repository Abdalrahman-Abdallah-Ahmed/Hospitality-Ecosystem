<?php

namespace App\Models;

use App\Enums\GatewayEventStatus;
use App\Enums\GatewayEventType;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A verified provider event (spec 036), stored once per provider and event id
 * so a resent webhook is never processed twice. The payload is for super
 * admins only. Never deleted.
 */
class GatewayEvent extends Model
{
    use Filterable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'provider', 'provider_event_id', 'type', 'hotel_group_id', 'order_id', 'payment_attempt_id', 'payment_id',
        'amount_minor', 'currency', 'provider_reference', 'failure_reason', 'status', 'payload', 'error',
        'received_at', 'processed_at',
    ];

    protected $casts = [
        'type' => GatewayEventType::class,
        'status' => GatewayEventStatus::class,
        'payload' => 'array',
        'amount_minor' => 'integer',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(HotelGroup::class, 'hotel_group_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
