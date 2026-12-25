<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\SaleCategory;
use App\Enums\SaleSource;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * One amount of money a hotel received (spec 049). Written only by
 * SaleService. It is never edited or deleted: a mistake is voided, once, with
 * a reason, and a voided sale counts nowhere.
 */
class Sale extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents;

    private const VOID_COLUMNS = ['voided_at', 'voided_by_user_id', 'void_reason', 'updated_at'];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'item',
        'category',
        'amount',
        'currency',
        'sold_at',
        'stay_id',
        'guest_id',
        'room_id',
        'booking_id',
        'reservation_id',
        'covered_amount',
        'covered_currency',
        'receipt_number',
        'source',
        'created_by_user_id',
    ];

    protected $casts = [
        'category' => SaleCategory::class,
        'source' => SaleSource::class,
        'amount' => 'decimal:2',
        'covered_amount' => 'decimal:2',
        'sold_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $sale): void {
            if ($sale->getOriginal('voided_at') !== null || array_diff(array_keys($sale->getDirty()), self::VOID_COLUMNS) !== []) {
                throw new RuntimeException('A sale is never edited; void it and add the correct one.');
            }
        });

        static::deleting(function (): void {
            throw new RuntimeException('A sale is never deleted; void it instead.');
        });
    }

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return [
            'item', 'category', 'amount', 'currency', 'sold_at', 'stay_id',
            'guest_id', 'room_id', 'booking_id', 'reservation_id', 'covered_amount', 'covered_currency', 'receipt_number', 'source',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** A deleted reservation's code is still shown on what it paid. */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class)->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * `?search=` on the sales list: the item, the receipt or the guest's name.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if ($term === null || $term === '') {
            return $query;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(fn (Builder $query) => $query
            ->where('item', 'ilike', $like)
            ->orWhere('receipt_number', 'ilike', $like)
            ->orWhereHas('guest', fn (Builder $guest) => $guest->whereRaw("concat_ws(' ', first_name, last_name) ilike ?", [$like])));
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('voided_at');
    }

    public function scopeVoided(Builder $query): void
    {
        $query->whereNotNull('voided_at');
    }

    public function eventLogName(): ?string
    {
        return $this->item;
    }
}
