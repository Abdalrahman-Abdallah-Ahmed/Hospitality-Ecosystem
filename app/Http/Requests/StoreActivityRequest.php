<?php

namespace App\Http\Requests;

use App\Enums\PriceBasis;
use App\Http\Requests\Concerns\ValidatesActivityPitchingAttributes;
use App\Http\Requests\Concerns\ValidatesActivityTimeframe;
use App\Http\Requests\Generic\GenericStoreRequest;
use Illuminate\Validation\Rule;

class StoreActivityRequest extends GenericStoreRequest
{
    use ValidatesActivityPitchingAttributes, ValidatesActivityTimeframe;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->withPitchingAttributeRules($this->withTimeframeRules(parent::rules())),
            // Never null: an activity's price always covers something. Left
            // out, a new activity is priced per person.
            'price_basis' => ['sometimes', Rule::enum(PriceBasis::class)],
            // Always the hotel's (spec 052); the model sets it.
            'currency' => ['prohibited'],
        ];
    }
}
