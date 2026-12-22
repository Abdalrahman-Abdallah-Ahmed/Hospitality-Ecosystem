<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhoneNumber;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

class CheckPairedRequest extends FormRequest
{
    use NormalizesPhoneNumber;

    /**
     * A local number is read with the country of the caller's hotel, so it
     * finds the device or user saved with the full one (spec 047).
     */
    protected function prepareForValidation(): void
    {
        if (is_string($phone = $this->input('phone_number'))) {
            $this->merge(['phone_number' => PhoneNormalizer::lookupDigits($phone, $this->user()?->hotel?->phoneCountry())]);
        }
    }

    public function authorize(): bool
    {
        return apiAuth();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone_number' => $this->phoneNumberRules(),
        ];
    }
}
