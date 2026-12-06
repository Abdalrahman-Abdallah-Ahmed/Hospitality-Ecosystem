<?php

namespace App\Models;

use App\Enums\NotificationKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * That an event already notified a user (spec 037, FR-011). Written only by
 * NotificationReceipts::claim(), never updated, and pruned after 90 days. A
 * delivery marker, not a business record, so it has no soft deletes.
 */
class NotificationReceipt extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'kind',
        'subject',
        'user_id',
        'created_at',
    ];

    protected $casts = [
        'kind' => NotificationKind::class,
        'created_at' => 'datetime',
    ];
}
