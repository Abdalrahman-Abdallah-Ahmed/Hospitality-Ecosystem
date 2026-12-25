<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PayReservationRequest extends FormRequest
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
            // What is left to pay when left out.
            'amount' => ['nullable', ...StoreSaleRequest::AMOUNT],
            'sold_at' => ['nullable', 'date'],
        ];
    }
}
