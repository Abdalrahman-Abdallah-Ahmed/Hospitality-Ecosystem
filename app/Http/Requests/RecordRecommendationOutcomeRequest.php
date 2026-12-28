<?php

namespace App\Http\Requests;

use App\Enums\OutcomeType;
use App\Models\Booking;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RecordRecommendationOutcomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return apiAuth();
    }

    /**
     * Staff see a booking's reference (WUT-GX7T), not its id, so `booking_id`
     * takes either. A reference is looked up in the recommendation's hotel
     * only; one that is not found is left as typed and fails the uuid rule.
     */
    protected function prepareForValidation(): void
    {
        $typed = $this->input('booking_id');

        if (! is_string($typed) || Str::isUuid($typed)) {
            return;
        }

        $id = Booking::where('hotel_id', $this->route('recommendation')->hotel_id)
            ->where('reference', strtoupper(trim($typed)))
            ->value('id');

        if ($id) {
            $this->merge(['booking_id' => $id]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // EXPIRED is absent on purpose: it means "the guest departed
            // undecided", which the nightly job concludes by elimination
            // rather than something a person observes and reports.
            'outcome' => ['required', Rule::in([
                OutcomeType::NOT_DELIVERED->value,
                OutcomeType::DELIVERED->value,
                OutcomeType::DECLINED->value,
                OutcomeType::ACCEPTED->value,
                OutcomeType::BOOKED->value,
            ])],
            'channel' => ['nullable', Rule::in(['whatsapp', 'face_to_face', 'phone', 'email'])],
            // A refusal with no reason tells you nothing you can act on.
            'decline_reason' => ['nullable', 'string', 'max:1000', 'required_if:outcome,'.OutcomeType::DECLINED->value],
            // The conversion is the commitment, so claiming one requires it.
            'booking_id' => ['nullable', 'uuid', 'exists:bookings,id', 'required_if:outcome,'.OutcomeType::BOOKED->value],
            'evidence_quote' => ['nullable', 'string', 'max:2000'],
            'occurred_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $notFound = __('No booking with this reference was found in this hotel.');

        return [
            'booking_id.uuid' => $notFound,
            'booking_id.exists' => $notFound,
        ];
    }
}
