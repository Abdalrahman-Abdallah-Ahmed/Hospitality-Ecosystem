<?php

namespace App\Services\Settings\Sections;

use App\Enums\NotificationKind;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Settings\SettingsSectionHandler;
use Illuminate\Validation\ValidationException;

/**
 * The hotel and account notice settings (spec 039, FR-025 – FR-027): each
 * hotel notice kind on or off, and whether it emails users who have not
 * chosen. A mandatory kind can never be turned off, nor its email.
 */
class NotificationsSection extends SettingsSectionHandler
{
    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        $errors = [];

        foreach ((array) ($values['kinds'] ?? []) as $value => $setting) {
            $kind = NotificationKind::tryFrom((string) $value);
            $path = "values.kinds.{$value}";

            if (! $kind || $kind->scope() !== 'hotel') {
                $errors[$path] = __('settings.errors.unknown_field', ['field' => $value]);

                continue;
            }

            if (! is_array($setting) || array_diff(array_keys($setting), ['enabled', 'email_default']) !== []) {
                $errors[$path] = __('Only enabled and email_default can be set for a notice.');

                continue;
            }

            foreach ($setting as $key => $on) {
                if (! is_bool($on)) {
                    $errors["{$path}.{$key}"] = __('validation.boolean', ['attribute' => $key]);
                } elseif ($key === 'email_default' && ! $kind->hasMail()) {
                    $errors["{$path}.{$key}"] = __('This notice is never emailed.');
                } elseif (! $on && $kind->mandatory()) {
                    $errors["{$path}.{$key}"] = __('settings.errors.mandatory_kind');
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }
}
