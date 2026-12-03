<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Credits used per AI action and per hotel (spec 035), from
 * CreditStatement::usage(). Credits only.
 *
 * @property array<string, mixed> $resource
 */
class CreditUsageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'from' => $this->resource['from'],
            'to' => $this->resource['to'],
            'total' => $this->resource['total'],
            'by_action' => $this->resource['by_action'],
            'by_hotel' => $this->resource['by_hotel'],
            'complete' => $this->resource['complete'],
        ];
    }
}
