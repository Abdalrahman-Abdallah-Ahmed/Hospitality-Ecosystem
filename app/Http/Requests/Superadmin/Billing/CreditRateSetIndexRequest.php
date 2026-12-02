<?php

namespace App\Http\Requests\Superadmin\Billing;

use App\Http\Requests\Generic\GenericIndexRequest;
use App\Models\CreditRateSet;

/** Credit-rate sets in the super-admin catalogue (spec 034). */
class CreditRateSetIndexRequest extends GenericIndexRequest
{
    protected function modelClass(): string
    {
        return CreditRateSet::class;
    }
}
