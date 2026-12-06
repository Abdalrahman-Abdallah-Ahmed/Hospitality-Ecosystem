<?php

namespace App\Http\Requests\Superadmin\Billing;

use Illuminate\Foundation\Http\FormRequest;

/** A later grace end, with a reason (spec 036, FR-022). */
class ExtendGraceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ends_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
