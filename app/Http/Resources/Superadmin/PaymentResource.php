<?php

namespace App\Http\Resources\Superadmin;

use App\Http\Resources\Billing\PaymentResource as HotelPaymentResource;
use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * A payment as a super admin sees it (spec 036): the hotel view plus the
 * provider, who recorded it and the note.
 *
 * @mixin Payment
 */
class PaymentResource extends HotelPaymentResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'provider' => $this->provider,
            'payment_attempt_id' => $this->payment_attempt_id,
            'recorded_by' => $this->recorded_by,
            'note' => $this->note,
        ];
    }
}
