<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A credit notice that was sent (spec 035, FR-024): once per threshold, period and arm. */
class CreditAlert extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['hotel_group_id', 'period_key', 'threshold', 'arm', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime', 'threshold' => 'integer', 'arm' => 'integer'];
}
