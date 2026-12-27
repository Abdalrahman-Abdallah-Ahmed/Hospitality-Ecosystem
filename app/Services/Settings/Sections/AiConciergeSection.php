<?php

namespace App\Services\Settings\Sections;

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Concierge\StaffHours;
use App\Services\Settings\SettingsSectionHandler;
use App\Support\Proactive\ProactiveSettings;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The AI concierge section (spec 039). Proactive settings sent in part are
 * laid over what applies already and validated as a whole, as on
 * PUT /api/hotel before the move (SPEC-073).
 */
class AiConciergeSection extends SettingsSectionHandler
{
    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        if (array_key_exists('proactive', $values)) {
            $this->validateProactive((array) $values['proactive'], (array) $next['proactive']);
        }

        if (($values['handoff_team_id'] ?? null) !== null && $subject instanceof Hotel) {
            $this->refuseForeignOrInactiveTeam($subject, (string) $values['handoff_team_id']);
        }

        return $values;
    }

    /** The handoff team must be one of this hotel's active teams. */
    private function refuseForeignOrInactiveTeam(Hotel $hotel, string $teamId): void
    {
        if (! app(StaffHours::class)->isActiveTeam($hotel, $teamId)) {
            throw ValidationException::withMessages(['values.handoff_team_id' => __('The handoff team must be one of this hotel\'s active teams.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $merged
     */
    private function validateProactive(array $sent, array $merged): void
    {
        if ($unknown = ProactiveSettings::unknownKeys($sent)) {
            throw ValidationException::withMessages([
                'values.proactive' => __('Unknown proactive setting [:settings].', ['settings' => implode(', ', $unknown)]),
            ]);
        }

        $validator = Validator::make($merged, ProactiveSettings::rules());

        if ($validator->fails()) {
            throw ValidationException::withMessages(['values.proactive' => $validator->errors()->first()]);
        }
    }
}
