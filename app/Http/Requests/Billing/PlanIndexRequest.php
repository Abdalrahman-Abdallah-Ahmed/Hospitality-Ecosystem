<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\Generic\GenericIndexRequest;
use App\Models\Plan;

/** Plans, for the owner's picker and the super-admin catalogue (spec 034). */
class PlanIndexRequest extends GenericIndexRequest
{
    protected function modelClass(): string
    {
        return Plan::class;
    }
}
