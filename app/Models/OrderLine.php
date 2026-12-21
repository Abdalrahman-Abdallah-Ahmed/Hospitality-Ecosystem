<?php

namespace App\Models;

use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One plan's part of an order (spec 034, 045): its price for a period, or the
 * price difference of an upgrade. The plan's name and version are copied when
 * the order is made, so the line explains itself after the plan is renamed.
 */
class OrderLine extends Model
{
    use Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'order_id', 'plan_name', 'plan_version', 'from_plan_name',
        'fee_minor', 'proration_numerator', 'proration_denominator', 'net_minor',
    ];

    protected $casts = [
        'plan_version' => 'integer',
        'fee_minor' => 'integer',
        'proration_numerator' => 'integer',
        'proration_denominator' => 'integer',
        'net_minor' => 'integer',
    ];
}
