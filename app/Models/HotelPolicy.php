<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\KnowledgeBaseCategory;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsHotelSideEvents;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class HotelPolicy extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsHotelSideEvents, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'title',
        'category',
        'content',
        'keywords',
        'is_active',
    ];

    protected $casts = [
        'category' => KnowledgeBaseCategory::class,
        'keywords' => 'array',
        'is_active' => 'boolean',
    ];

    public function chunks(): MorphMany
    {
        return $this->morphMany(KnowledgeChunk::class, 'chunkable');
    }

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return ['title', 'category', 'keywords', 'is_active'];
    }

    public function eventLogName(): ?string
    {
        return $this->title;
    }

    /**
     * @return list<string>
     */
    public function eventNameOnlyAttributes(): array
    {
        return ['content'];
    }
}
