<?php

namespace App\Http\Requests;

use App\Enums\SaleCategory;
use App\Http\Requests\Generic\GenericIndexRequest;
use Illuminate\Validation\Rule;

/**
 * The sales list and its totals. Both take the same filters; the totals
 * ignore `voided`, sort and paging.
 */
class SaleIndexRequest extends GenericIndexRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Refused rather than ignored: the totals would not follow it.
            'filter' => ['prohibited'],
            'sort' => ['nullable', Rule::in(['sold_at', '-sold_at', 'amount', '-amount'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['nullable', Rule::enum(SaleCategory::class)],
            'guest_id' => ['nullable', 'uuid', 'prohibited_if_accepted:no_guest'],
            'no_guest' => ['nullable', 'boolean'],
            'voided' => ['nullable', 'boolean'],
        ];
    }
}
