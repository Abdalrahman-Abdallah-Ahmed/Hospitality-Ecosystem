<?php

namespace App\Http\Requests\Superadmin\Billing;

use App\Http\Requests\Generic\GenericIndexRequest;
use App\Models\TopupPack;

/** Top-up packs in the super-admin catalogue (spec 034). */
class TopupPackIndexRequest extends GenericIndexRequest
{
    protected function modelClass(): string
    {
        return TopupPack::class;
    }
}
