<?php

namespace App\Http\Requests\Superadmin\Billing;

use App\Http\Requests\Generic\GenericIndexRequest;
use App\Models\ExchangeRate;

/** Exchange rates in the super-admin catalogue (spec 034). */
class ExchangeRateIndexRequest extends GenericIndexRequest
{
    protected function modelClass(): string
    {
        return ExchangeRate::class;
    }
}
