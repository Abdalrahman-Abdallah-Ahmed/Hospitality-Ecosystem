<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account's credit balance (spec 035), from CreditStatement::balance().
 * Credits only: no rate, cost or currency.
 *
 * @property array<string, mixed> $resource
 */
class CreditBalanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'balance' => $this->resource['balance'],
            'state' => $this->resource['state'],
            'overdraft' => $this->resource['overdraft'],
            'period' => $this->resource['period'],
            'plan_credits' => $this->resource['plan_credits'],
            'other_grants' => $this->resource['other_grants'],
            'onboarding' => $this->resource['onboarding'],
        ];
    }
}
