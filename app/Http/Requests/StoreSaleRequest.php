<?php

namespace App\Http\Requests;

use App\Enums\SaleCategory;
use App\Support\Import\AmountParser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleRequest extends FormRequest
{
    /** What was received: above zero, in whole cents. */
    public const AMOUNT = ['numeric', 'decimal:0,2', 'gt:0', 'max:'.AmountParser::MAX];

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
            'item' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::notIn([SaleCategory::ROOMS->value]), Rule::enum(SaleCategory::class)],
            'amount' => ['required', ...self::AMOUNT],
            'currency' => ['nullable', 'string', 'alpha:ascii', 'size:3'],
            // With no offset it is the hotel's local time.
            'sold_at' => ['nullable', 'date'],
            'stay_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['category.not_in' => SaleCategory::roomsRefusal()];
    }
}
