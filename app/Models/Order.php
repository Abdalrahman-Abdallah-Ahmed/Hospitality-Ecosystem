<?php

namespace App\Models;

use App\Enums\OrderKind;
use App\Enums\PaymentAttemptStatus;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\Freezable;
use App\Support\Billing\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * What an account owes for a period, an upgrade, a hotel added mid-period, or
 * a correction (spec 034). Amounts are in the currency's minor unit.
 *
 * Frozen once written. Only paid_at and payment_reference change, and only
 * through SubscriptionPayments::confirmPaid(); due_at moves only when the
 * order's automatic charge fails (spec 036). A correction is a new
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
        'reason', 'created_by', 'topup_pack_id', 'topup_terms', 'due_at',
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
        'due_at' => 'datetime',
    ];

    protected function writableWhenFrozen(): array
    {
        return ['paid_at', 'payment_reference', 'due_at'];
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

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }

    /**
     * Orders that are overdue (spec 036, R4): past their due date, unpaid and
     * not voided. The one definition of overdue: grace, lifting, the plan
     * choice block and every overdue list read it.
     */
    public function scopeOverdue(Builder $query, ?CarbonInterface $at = null): Builder
    {
        return $query
            ->whereNotNull('orders.due_at')
            ->where('orders.due_at', '<=', $at ?? now())
            ->whereNull('orders.paid_at')
            ->notVoided();
    }

    /**
     * Overdue amounts per currency, with the oldest due date: grouped on top of
     * an overdue() query. Add a group column (subscription_id) for several
     * subscriptions at once.
     */
    public function scopeOverdueTotals(Builder $query): Builder
    {
        return $query
            ->selectRaw('orders.currency, sum(orders.total_minor) as total_minor, count(*) as orders, min(orders.due_at) as oldest_due_at')
            ->groupBy('orders.currency')
            ->orderBy('orders.currency');
    }

    /**
     * The client shape of overdueTotals() rows, wherever they are shown.
     *
     * @param  iterable<object>  $rows
     * @return list<array{currency: string, total_minor: int, orders: int}>
     */
    public static function formatOverdueTotals(iterable $rows): array
    {
        return collect($rows)
            ->map(fn ($row) => ['currency' => $row->currency, 'total_minor' => (int) $row->total_minor, 'orders' => (int) $row->orders])
            ->values()
            ->all();
    }

    /** Whether the order is overdue; `voided` is read from a withExists() when the list loaded it. */
    public function isOverdue(): bool
    {
        return $this->due_at !== null && $this->due_at->lte(now()) && $this->paid_at === null
            && ! ($this->getAttribute('voided') ?? $this->isVoided());
    }

    /**
     * For an order list (spec 036): its payment, whether a gateway attempt is
     * still pending, and whether it was voided, so a resource reads them with
     * no query per row.
     */
    public function scopeWithPaymentState(Builder $query): Builder
    {
        return $query->with('payment')->withExists([
            'attempts as payment_in_progress' => fn ($attempts) => $attempts->where('status', PaymentAttemptStatus::PENDING),
            'voidingAdjustment as voided',
        ]);
    }

    /** The adjustment that voided this order, if any. */
    public function voidingAdjustment(): HasOne
    {
        return $this->hasOne(self::class, 'voids_order_id');
    }

    public function scopeNotVoided(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($voids) => $voids->selectRaw('1')
            ->from('orders as voids')
            ->whereColumn('voids.voids_order_id', 'orders.id'));
    }

    public function eventLogName(): ?string
    {
        return Money::format($this->total_minor, $this->currency);
    }
}
