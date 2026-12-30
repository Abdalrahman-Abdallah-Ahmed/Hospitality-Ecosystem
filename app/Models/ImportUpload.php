<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ImportKind;
use App\Enums\ImportUploadStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * An uploaded file of rooms, activities or sales (spec 055): the first rows of
 * each sheet for the matching screen, the choices last confirmed, and the
 * result of its latest check or import. What it did lasts in the activity log.
 *
 * Not soft-deletable: it holds hotel data that must really go when it is
 * discarded or expires.
 */
class ImportUpload extends Model
{
    use BelongsToHotel, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'kind',
        'uploaded_by',
        'imported_by',
        'file_name',
        'file_path',
        'sheets',
        'options',
        'status',
        'result',
        'expires_at',
    ];

    protected $attributes = ['status' => ImportUploadStatus::WAITING->value];

    protected $casts = [
        'kind' => ImportKind::class,
        'sheets' => 'array',
        'options' => 'array',
        'status' => ImportUploadStatus::class,
        'result' => 'array',
        'expires_at' => 'datetime',
    ];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Who pressed Import: the job works in their name. */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }

    public static function disk(): string
    {
        return config('reservation_import.disk');
    }

    public function deleteFile(): void
    {
        if ($this->file_path !== null) {
            Storage::disk(self::disk())->delete($this->file_path);
        }
    }
}
