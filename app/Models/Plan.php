<?php

namespace App\Models;

use App\Enums\PlanStatus;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product for sale (spec 034). Its prices live on versions; the current one
 * is what new subscribers get.
 */
class Plan extends Model
{
    use Filterable, HasUuids, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['code', 'name', 'description', 'status', 'current_version_id'];

    protected $casts = [
        'status' => PlanStatus::class,
        'is_free_fallback' => 'boolean',
    ];

    /** @var list<string> */
    public array $searchable = ['code', 'name'];

    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'current_version_id');
    }

    /** Plans an account can choose: published, with a published current version. */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->where('status', PlanStatus::PUBLISHED)->whereNotNull('current_version_id');
    }

    /**
     * The plan accounts fall back to when a trial or a cancellation ends
     * (spec 044): offered and marked. At most one, by a partial unique index.
     * The mark is set only through PlanCatalogue::setFreeFallback().
     */
    public function scopeFreeFallback(Builder $query): Builder
    {
        return $query->offered()->where('is_free_fallback', true);
    }

    public function eventLogName(): ?string
    {
        return $this->name;
    }
}
