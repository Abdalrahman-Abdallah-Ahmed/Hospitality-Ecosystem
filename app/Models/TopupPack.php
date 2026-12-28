<?php

namespace App\Models;

use App\Enums\PlanStatus;
use App\Models\Concerns\Filterable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Extra AI credits offered for sale (spec 034, D24). Price net of VAT, in the
 * currency's minor unit. Purchase is the credit ledger's work (SPEC-111).
 */
class TopupPack extends Model
{
    use Filterable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['name', 'credits', 'price_minor', 'currency', 'validity_months', 'status'];

    protected $casts = [
        'credits' => 'integer',
        'price_minor' => 'integer',
        'validity_months' => 'integer',
        'status' => PlanStatus::class,
    ];

    public function eventLogName(): ?string
    {
        return $this->name;
    }
}
