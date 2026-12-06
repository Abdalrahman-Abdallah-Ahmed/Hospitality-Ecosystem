<?php

namespace App\Models;

use App\Enums\PaymentMethodKind;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One confirmed payment of one order (spec 036). Written only by
 * SubscriptionPayments::confirmPaid(), whoever paid: the gateway, the owner's
 * saved method, or a super admin by hand. One per order (no partial
 * payments), never edited, never deleted.
 */
class Payment extends Model
{
    use Filterable, Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    const UPDATED_AT = null;

    protected $fillable = [
        'hotel_group_id', 'order_id', 'method', 'provider', 'reference', 'amount_minor', 'currency',
        'received_at', 'payment_attempt_id', 'recorded_by', 'note',
    ];

    protected $casts = [
        'method' => PaymentMethodKind::class,
        'amount_minor' => 'integer',
        'received_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'payment_attempt_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
