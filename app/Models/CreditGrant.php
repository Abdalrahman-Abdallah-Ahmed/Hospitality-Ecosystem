<?php

namespace App\Models;

use App\Enums\CreditGrantSource;
use App\Enums\CreditScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Credits added to an account (spec 035): a trial, a period's allowance, an
 * upgrade, a top-up, a hotel's onboarding allowance, or a manual grant.
 *
 * Only App\Services\Billing\CreditLedger writes it. `remaining` and
 * `expired_at` are caches of the ledger entries drawn from this grant; they
 * are not fillable, and the ledger rebuild reproduces them.
 */
class CreditGrant extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_group_id', 'hotel_id', 'source', 'scope', 'origin_type', 'origin_id', 'credits',
        'starts_at', 'expires_at', 'idempotency_key', 'reason', 'created_by',
    ];

    protected $casts = [
        'source' => CreditGrantSource::class,
        'scope' => CreditScope::class,
        'credits' => 'integer',
        'remaining' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'expired_at' => 'datetime',
    ];

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    /** Grants that can still be spent at $at. */
    public function scopeSpendable(Builder $query, ?CarbonInterface $at = null): Builder
    {
        return $query->whereNull('expired_at')
            ->where('remaining', '>', 0)
            ->where('expires_at', '>', $at ?? now());
    }
}
