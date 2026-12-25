<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsHotelSideEvents;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ActivityCategory extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsHotelSideEvents;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'name',
        'slug',
        'description',
    ];

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'category_id');
    }

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return ['name', 'slug', 'description'];
    }

    public function eventLogName(): ?string
    {
        return $this->name;
    }
}
