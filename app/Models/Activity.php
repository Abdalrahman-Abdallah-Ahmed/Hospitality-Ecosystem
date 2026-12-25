<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ActivityAudience;
use App\Enums\PriceBasis;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use App\Support\Activities\ActivityImpact;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Activity extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * The bookings the last change left without a place (spec 048), or null
     * when it did not concern them. Not stored.
     */
    public ?ActivityImpact $impact = null;

    protected $fillable = [
        'hotel_id',
        'category_id',
        'name',
        'description',
        'price',
        'price_basis',
        'currency',
        'is_active',
        'available_from',
        'available_until',
        'operating_hours',
        'unavailable_periods',
        'audience',
        'duration_days',
        'daily_capacity',
    ];

    // The database default, so a new activity reads the same before a reload.
    protected $attributes = ['price_basis' => PriceBasis::PER_PERSON->value];

    protected $casts = [
        'price' => 'decimal:2',
        'price_basis' => PriceBasis::class,
        'is_active' => 'boolean',
        'available_from' => 'date',
        'available_until' => 'date',
        'operating_hours' => 'array',
        'unavailable_periods' => 'array',
        'audience' => ActivityAudience::class,
        'duration_days' => 'integer',
        'daily_capacity' => 'integer',
    ];

    public function eventLoggedAttributes(): array
    {
        return [
            'category_id', 'name', 'description', 'price', 'price_basis', 'currency', 'is_active',
            'available_from', 'available_until', 'operating_hours', 'unavailable_periods',
            'audience', 'duration_days', 'daily_capacity',
        ];
    }

    /**
     * An activity is priced in the hotel's currency, which nobody chooses
     * (spec 052). One priced before the hotel changed currency keeps it until
     * its price is changed.
     */
    protected static function booted(): void
    {
        static::saving(function (self $activity): void {
            if ($activity->exists ? $activity->isDirty('price') : blank($activity->currency)) {
                $activity->currency = Hotel::withoutGlobalScopes()->findOrFail($activity->hotel_id)->mainCurrency();
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ActivityCategory::class, 'category_id');
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(Recommendation::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function eventLogName(): ?string
    {
        return $this->name;
    }
}
