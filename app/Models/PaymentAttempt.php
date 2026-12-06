<?php

namespace App\Models;

use App\Enums\GatewayEventType;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentAttemptTrigger;
use App\Models\Concerns\Filterable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    /** A page this close to closing is not given back to the owner (FR-002a). */
    public const OPEN_MARGIN_MINUTES = 2;

    /** The failure reason of an attempt whose page the provider could not open. */
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    protected $fillable = [
        'hotel_group_id', 'order_id', 'provider', 'trigger', 'status', 'provider_session_id',
        'failure_reason', 'started_by', 'completed_at', 'checkout_url', 'expires_at',
    ];

    protected $casts = [
        'trigger' => PaymentAttemptTrigger::class,
        'status' => PaymentAttemptStatus::class,
        'completed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /**
     * The provider page is still open and not about to close (spec 038,
     * FR-002a): starting a payment again sends the owner back to it. A
     * declined try does not close it: the page takes more tries until
     * `billing.gateway.failed_tries_per_page` of them have failed.
     */
    public function isOpen(): bool
    {
        return $this->checkout_url !== null
            && $this->expires_at?->gt(now()->addMinutes(self::OPEN_MARGIN_MINUTES)) === true
            && ($this->status === PaymentAttemptStatus::PENDING
                || ($this->status === PaymentAttemptStatus::FAILED && $this->failedTries()->count() < self::failedTriesPerPage()));
    }

    /** The attempts isOpen() is true for. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNotNull('checkout_url')
            ->where('expires_at', '>', now()->addMinutes(self::OPEN_MARGIN_MINUTES))
            ->where(fn (Builder $query) => $query->where('status', PaymentAttemptStatus::PENDING)
                ->orWhere(fn (Builder $query) => $query->where('status', PaymentAttemptStatus::FAILED)
                    ->has('failedTries', '<', self::failedTriesPerPage())));
    }

    /**
     * Still worth asking the provider about (spec 038, FR-009): pending, or
     * failed on a page that took more tries, until some hours after the page
     * closed. A success found later still pays the order.
     */
    public function isCheckable(): bool
    {
        return match ($this->status) {
            PaymentAttemptStatus::PENDING => true,
            PaymentAttemptStatus::FAILED => $this->expires_at?->gt(self::checkCutoff()) === true,
            default => false,
        };
    }

    /** The attempts isCheckable() is true for. */
    public function scopeCheckable(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->where('status', PaymentAttemptStatus::PENDING)
            ->orWhere(fn (Builder $query) => $query->where('status', PaymentAttemptStatus::FAILED)
                ->where('expires_at', '>', self::checkCutoff())));
    }

    /** Pages whose `expires_at` is before this are no longer checked (FR-010). */
    public static function checkCutoff(): CarbonInterface
    {
        return now()->subHours((int) config('billing.gateway.status_check_hours'));
    }

    private static function failedTriesPerPage(): int
    {
        return max(1, (int) config('billing.gateway.failed_tries_per_page'));
    }

    /** The provider's reports of a declined try on this attempt's page. */
    public function failedTries(): HasMany
    {
        return $this->hasMany(GatewayEvent::class)->where('type', GatewayEventType::PAYMENT_FAILED);
    }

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
