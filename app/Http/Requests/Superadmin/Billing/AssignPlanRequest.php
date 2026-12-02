<?php

namespace App\Http\Requests\Superadmin\Billing;

use Illuminate\Foundation\Http\FormRequest;

class AssignPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan_version_id' => ['required', 'uuid', 'exists:plan_versions,id'],
            'apply' => ['sometimes', 'in:now,renewal'],
            'activate_without_payment' => ['sometimes', 'boolean'],
        ];
    }
}
