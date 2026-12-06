<?php

namespace App\Models;

use App\Enums\NotificationKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Whether a user wants one notice kind by email (spec 037, FR-014). It belongs
 * to the user, not to a hotel, and applies in every hotel they reach. A
 * setting overwritten in place, so it has no soft deletes (plan, Complexity
 * Tracking).
 */
class NotificationPreference extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'kind',
        'email',
    ];

    protected $casts = [
        'kind' => NotificationKind::class,
        'email' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
