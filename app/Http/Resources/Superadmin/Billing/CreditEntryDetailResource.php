<?php

namespace App\Http\Resources\Superadmin\Billing;

use App\Http\Resources\Billing\CreditEntryResource;

/** A ledger line for super admins (spec 035): with its rate, rate set, meter event and actor. */
class CreditEntryDetailResource extends CreditEntryResource
{
    protected bool $details = true;
}
