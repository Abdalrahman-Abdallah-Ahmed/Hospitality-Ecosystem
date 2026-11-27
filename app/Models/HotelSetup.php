<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\HotelSetupStatus;
use App\Enums\PropertyPreset;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hotel's setup wizard state (spec 033): whether a preset was applied, what
 * it created (so undo can remove exactly that), and whether the owner
 * dismissed the reminder. One row per hotel, created lazily.
 *
 * No SoftDeletes on purpose: the row is state, not a record anyone deletes.
 * Undo resets it, and it goes with its hotel (cascade).
 */
class HotelSetup extends Model
{
    use BelongsToHotel, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'status',
        'preset',
        'answers',
        'room_plan',
        'created_records',
        'settings_filled',
        'applied_by',
        'applied_at',
        'reminder_dismissed_at',
    ];

    protected $casts = [
        'status' => HotelSetupStatus::class,
        'preset' => PropertyPreset::class,
        'answers' => 'array',
        'room_plan' => 'array',
        'created_records' => 'array',
        'settings_filled' => 'array',
        'applied_at' => 'datetime',
        'reminder_dismissed_at' => 'datetime',
    ];

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function isCompleted(): bool
    {
        return $this->status === HotelSetupStatus::COMPLETED;
    }
}
