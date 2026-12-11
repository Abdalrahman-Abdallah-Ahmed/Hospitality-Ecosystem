<?php

namespace App\Services\Concierge;

use App\Models\Hotel;
use App\Models\Team;
use App\Support\Settings\HotelSettings;
use App\Support\TimeWindow;
use Carbon\CarbonInterface;

/**
 * When the hotel's staff take handoffs from the AI concierge (spec 039,
 * FR-013). The concierge itself answers at all hours: working hours only say
 * whether a person is there now, and which team gets the guest.
 */
class StaffHours
{
    /** Whether staff are available now. No working hours set: always. */
    public function available(Hotel $hotel, ?CarbonInterface $now = null): bool
    {
        $hours = HotelSettings::for($hotel)->get('ai_concierge.working_hours');

        if (! is_array($hours) || ! isset($hours['start'], $hours['end'])) {
            return true;
        }

        // Equal start and end: no hours set, staff always there.
        if ($hours['start'] === $hours['end']) {
            return true;
        }

        $local = ($now ?? now())->copy()->setTimezone($hotel->timezone ?: 'UTC');
        $days = array_map('intval', (array) ($hours['days'] ?? range(1, 7)));

        return TimeWindow::contains($hours['start'], $hours['end'], $local->format('H:i'))
            && in_array($local->dayOfWeekIso, $days, true);
    }

    /** What the guest is told when they are handed to staff out of hours. */
    public function afterHoursMessage(Hotel $hotel, string $locale): string
    {
        $settings = HotelSettings::for($hotel);

        return $settings->get('ai_concierge.after_hours_message')
            ?: __('concierge.after_hours_reply', ['start' => $settings->get('ai_concierge.working_hours.start') ?? ''], $locale);
    }

    /** The team escalations go to, when it is still one of the hotel's active teams. */
    public function handoffTeamId(Hotel $hotel): ?string
    {
        $teamId = HotelSettings::for($hotel)->get('ai_concierge.handoff_team_id');

        return $teamId && $this->isActiveTeam($hotel, $teamId) ? $teamId : null;
    }

    /** Whether the team is one of this hotel's, and active. */
    public function isActiveTeam(Hotel $hotel, string $teamId): bool
    {
        return Team::withoutGlobalScope('hotel')->whereKey($teamId)->where('hotel_id', $hotel->getKey())->where('is_active', true)->exists();
    }
}
