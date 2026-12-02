<?php

namespace App\Http\Resources\Superadmin\Billing;

use App\Models\TopupPack;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TopupPack */
class TopupPackResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'credits' => $this->credits,
            'price_minor' => $this->price_minor,
            'currency' => $this->currency,
            'validity_months' => $this->validity_months,
            'status' => $this->status->value,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
