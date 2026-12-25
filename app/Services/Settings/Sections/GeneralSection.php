<?php

namespace App\Services\Settings\Sections;

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Settings\SettingsSectionHandler;

/**
 * The General section (spec 039). The hotel's own currency is never also in
 * its list of other accepted ones (spec 052), whichever of the two changed.
 */
class GeneralSection extends SettingsSectionHandler
{
    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        if (! $subject instanceof Hotel || ! array_intersect_key($values, ['currency' => null, 'accepted_currencies' => null])) {
            return $values;
        }

        $currency = $values['currency'] ?? $subject->currency;
        $values['accepted_currencies'] = array_values(array_diff(
            $values['accepted_currencies'] ?? $subject->accepted_currencies,
            [$currency],
        ));

        return $values;
    }
}
