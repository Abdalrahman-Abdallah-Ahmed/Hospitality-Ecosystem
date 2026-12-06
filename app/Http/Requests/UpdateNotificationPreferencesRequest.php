<?php

namespace App\Http\Requests;

use App\Enums\NotificationKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The signed-in user's email choices (spec 037, FR-014, FR-015): only kinds
 * they can receive, that send email, and whose email is not mandatory.
 */
class UpdateNotificationPreferencesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array', 'min:1', 'max:50'],
            'preferences.*.kind' => ['required', Rule::enum(NotificationKind::class)],
            'preferences.*.email' => ['required', 'boolean'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($this->input('preferences') as $i => $preference) {
                $kind = NotificationKind::from($preference['kind']);
                $error = match (true) {
                    ! $kind->receivableBy($this->user()) => "You do not receive {$kind->value} notices.",
                    ! $kind->hasMail() => "{$kind->value} is never emailed.",
                    $kind->mandatory() && ! filter_var($preference['email'], FILTER_VALIDATE_BOOLEAN) => "{$kind->value} is mandatory; its email cannot be switched off.",
                    default => null,
                };

                if ($error !== null) {
                    $validator->errors()->add("preferences.{$i}.kind", $error);
                }
            }
        }];
    }
}
