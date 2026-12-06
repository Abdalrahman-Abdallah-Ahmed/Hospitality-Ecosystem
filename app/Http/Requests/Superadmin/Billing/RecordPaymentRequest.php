<?php

namespace App\Http\Requests\Superadmin\Billing;

use App\Enums\PaymentMethodKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A payment a super admin records by hand (spec 036, FR-026). Never `gateway`. */
class RecordPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['required', Rule::in(array_map(fn (PaymentMethodKind $kind) => $kind->value, PaymentMethodKind::manualCases()))],
            'reference' => ['required', 'string', 'max:255'],
            // A date, or a date and time, up to now: earlier today with a time is fine.
            'received_at' => ['required', 'date', 'before_or_equal:now'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
