<?php

namespace App\Http\Requests;

use App\Rules\FullPhoneNumber;
use App\Support\Localization\Locale;
use App\Support\Money\Currencies;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $country = is_string($input = $this->input('hotel.country_code')) ? $input : null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'hotel' => ['required', 'array'],
            'hotel.name' => ['required', 'string', 'max:255', 'unique:hotels,name'],
            'hotel.city' => ['required', 'string', 'max:255'],
            'hotel.country_code' => ['nullable', 'string', 'size:2'],
            'hotel.address' => ['nullable', 'string', 'max:255'],
            'hotel.timezone' => ['nullable', 'string', 'max:255'],
            'hotel.currency' => ['nullable', 'string', Rule::in(Currencies::codes())],
            'hotel.email' => ['nullable', 'string', 'email', 'max:255', 'unique:hotels,email'],
            'hotel.phone' => ['nullable', 'string', 'max:255', new FullPhoneNumber($country, allowShort: true)],
            'hotel.whatsapp_number' => ['nullable', 'string', 'max:255', new FullPhoneNumber($country)],
            'password' => ['required', 'confirmed', 'min:8'],
            'hotel.language' => ['sometimes', 'string', Rule::in(Locale::SUPPORTED)],
        ];
    }
}
