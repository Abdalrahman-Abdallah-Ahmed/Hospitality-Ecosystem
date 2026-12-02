<?php

namespace App\Models;

use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One hotel's part of an order (spec 034). Hotel name, room count and band are
 * copied at the moment the order was made, so the line explains itself even
 * after the hotel changes or is deleted.
 */
class OrderLine extends Model
{
    use Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'order_id', 'hotel_id', 'hotel_name', 'room_count', 'band_min_rooms', 'band_max_rooms',
        'fee_minor', 'proration_numerator', 'proration_denominator', 'net_minor',
    ];

    protected $casts = [
        'room_count' => 'integer',
        'band_min_rooms' => 'integer',
        'band_max_rooms' => 'integer',
        'fee_minor' => 'integer',
        'proration_numerator' => 'integer',
        'proration_denominator' => 'integer',
        'net_minor' => 'integer',
    ];
}
