<?php

namespace App\Http\Requests;

use App\Models\Reservation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Which change to a reservation to preview (spec 046). `stay_ids` narrows a
 * no-show or check-out to some of its rooms.
 */
class ReservationBookingImpactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return apiAuth();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Reservation $reservation */
        $reservation = $this->route('reservation');

        return [
            'action' => ['required', Rule::in(['cancel', 'no_show', 'check_out', 'delete'])],
            'stay_ids' => ['sometimes', 'array', 'min:1', 'max:100', 'prohibited_if:action,cancel,delete'],
            'stay_ids.*' => ['uuid', Rule::exists('stays', 'id')->where('reservation_id', $reservation->id)->whereNull('deleted_at')],
        ];
    }
}
