<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PayBookingRequest extends FormRequest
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
        return [
            // The booking's own value when left out.
            'amount' => ['nullable', ...StoreSaleRequest::AMOUNT],
            'sold_at' => ['nullable', 'date'],
        ];
    }
}
