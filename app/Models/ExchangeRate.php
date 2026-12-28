<?php

namespace App\Models;

use App\Models\Concerns\Filterable;
use App\Models\Concerns\Freezable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * USD per unit of a plan currency, for margin only (spec 034). Append only:
 * a new rate is a new row with its own effective date.
 */
class ExchangeRate extends Model
{
    use Filterable, Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['currency', 'usd_per_unit', 'effective_from', 'created_by'];

    protected $casts = [
        'usd_per_unit' => 'decimal:8',
        'effective_from' => 'date',
    ];

    /** The rate in effect on a day: the latest one effective on or before it. */
    public static function forDate(string $currency, CarbonInterface $date): ?self
    {
        return static::query()
            ->where('currency', $currency)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->orderByDesc('effective_from')
            ->first();
    }

    public function eventLogName(): ?string
    {
        return $this->currency;
    }
}
