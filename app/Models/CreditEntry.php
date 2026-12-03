<?php

namespace App\Models;

use App\Enums\CreditEntryKind;
use App\Exceptions\DomainRuleException;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an account's credit ledger (spec 035). Never changed and never
 * deleted (FR-002): a correction is a new entry.
 *
 * `credits` is signed: positive for grants, negative for everything that
 * draws from them. A debit spanning several grants is several entries of the
 * same meter event; the part no grant covers has no grant (an overdraft).
 */
class CreditEntry extends Model
{
    use Filterable, HasUuids;

    public const UPDATED_AT = null;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_group_id', 'hotel_id', 'kind', 'credits', 'credit_grant_id',
        'meter_event_id', 'feature_code', 'quantity', 'rate', 'credit_rate_set_id', 'actor_id', 'reason', 'occurred_at',
    ];

    protected $casts = [
        'kind' => CreditEntryKind::class,
        'credits' => 'integer',
        'quantity' => 'integer',
        'rate' => 'integer',
        'occurred_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new DomainRuleException('Credit ledger entries cannot be changed.'));
        static::deleting(fn () => throw new DomainRuleException('Credit ledger entries cannot be deleted.'));
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(CreditGrant::class, 'credit_grant_id');
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }
}
