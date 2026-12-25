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
            // Received, in `currency`. What is left to pay when left out, in
            // the reservation's own currency only.
            'amount' => ['nullable', ...StoreSaleRequest::AMOUNT],
            // The reservation's when left out (spec 052).
            'currency' => ['nullable', 'string', 'alpha:ascii', 'size:3'],
            // What it covers, in the reservation's currency: with another only.
            'covered_amount' => ['nullable', ...StoreSaleRequest::AMOUNT],
            'sold_at' => ['nullable', 'date'],
        ];
    }
}
