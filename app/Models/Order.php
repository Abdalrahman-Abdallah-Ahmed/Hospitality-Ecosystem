<?php

namespace App\Models;

use App\Enums\OrderKind;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What an account owes for a period, an upgrade, a hotel added mid-period, or
 * a correction (spec 034). Amounts are in the currency's minor unit.
 *
 * Frozen once written. Only paid_at and payment_reference change, and only
 * through SubscriptionPayments::confirmPaid(). A correction is a new
 * `adjustment` order; voiding one points at it through voids_order_id.
 */
class Order extends Model
{
    use Filterable, Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_group_id', 'subscription_id', 'subscription_period_id', 'kind', 'service_from', 'service_to',
        'currency', 'net_minor', 'vat_rate', 'vat_minor', 'total_minor', 'idempotency_key', 'voids_order_id',
        'reason', 'created_by', 'topup_pack_id', 'topup_terms',
    ];

    protected $casts = [
        'kind' => OrderKind::class,
        'service_from' => 'datetime',
        'service_to' => 'datetime',
        'net_minor' => 'integer',
        'vat_minor' => 'integer',
        'total_minor' => 'integer',
        'paid_at' => 'datetime',
        'topup_terms' => 'array',
    ];

    protected function writableWhenFrozen(): array
    {
        return ['paid_at', 'payment_reference'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function topupPack(): BelongsTo
    {
        return $this->belongsTo(TopupPack::class);
    }

    /** Whether an adjustment voided this order. */
    public function isVoided(): bool
    {
        return self::query()->where('voids_order_id', $this->id)->exists();
    }

    public function scopeNotVoided(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($voids) => $voids->selectRaw('1')
            ->from('orders as voids')
            ->whereColumn('voids.voids_order_id', 'orders.id'));
    }
}
