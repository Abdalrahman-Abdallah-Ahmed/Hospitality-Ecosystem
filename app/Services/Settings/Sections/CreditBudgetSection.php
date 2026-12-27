<?php

namespace App\Services\Settings\Sections;

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Settings\SettingsSectionHandler;
use App\Support\Settings\AccountSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner's credit budget (spec 039, FR-044, FR-048). Hotel limits sent in
 * part are laid over the stored ones, and a null removes a hotel's limit;
 * only the account's own hotels can have one.
 */
class CreditBudgetSection extends SettingsSectionHandler
{
    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        if (! array_key_exists('hotel_limits', $values)) {
            return $values;
        }

        /** @var HotelGroup $subject */
        $sent = (array) $values['hotel_limits'];
        $ids = array_map('strval', array_keys($sent));

        if ($invalid = array_filter($ids, fn (string $id) => ! Str::isUuid($id))) {
            throw ValidationException::withMessages([
                'values.hotel_limits' => __('Hotel limits are keyed by hotel id; [:ids] is not one.', ['ids' => implode(', ', $invalid)]),
            ]);
        }

        $own = $subject->hotels()->whereIn('id', $ids)->pluck('id')->all();

        if ($foreign = array_diff($ids, $own)) {
            throw ValidationException::withMessages([
                'values.hotel_limits' => __('Unknown hotel [:ids] for this account.', ['ids' => implode(', ', $foreign)]),
            ]);
        }

        $limits = [...(array) AccountSettings::for($subject)->get('credit_budget.hotel_limits'), ...$sent];
        $values['hotel_limits'] = array_map('intval', array_filter($limits, fn ($limit) => $limit !== null));

        return $values;
    }
}
