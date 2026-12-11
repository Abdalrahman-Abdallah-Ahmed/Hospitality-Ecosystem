<?php

namespace App\Services\Concierge;

use App\Enums\MeterFeature;
use App\Enums\NotificationKind;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\MeterEvent;
use App\Services\Notifications\StaffNotices;
use App\Support\Settings\HotelSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The hotel-wide daily cap on AI concierge messages (spec 039, FR-015 –
 * FR-020, research R4). Counted from the meter rows already written: one per
 * concierge reply to a guest (however WhatsApp splits it) and one per
 * proactive message, in the hotel's local day. A refused or failed
 * generation is never metered, so it never counts.
 */
class DailyAiMessageCap
{
    public function __construct(private readonly StaffNotices $notices) {}

    /** Null when the hotel has no cap. */
    public function cap(Hotel $hotel): ?int
    {
        $cap = HotelSettings::for($hotel)->get('ai_concierge.daily_message_cap');

        return $cap === null ? null : (int) $cap;
    }

    public function used(Hotel $hotel, ?CarbonInterface $now = null): int
    {
        [$from, $to] = $this->localDay($hotel, $now ?? now());

        return MeterEvent::query()
            ->where('hotel_id', $hotel->getKey())
            ->whereBetween('occurred_at', [$from, $to])
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $replies) => $replies
                    ->where('feature_code', MeterFeature::AI_MESSAGES->value)
                    ->where('source_type', (new Guest)->getMorphClass()))
                ->orWhere('feature_code', MeterFeature::PROACTIVE_MESSAGES_SENT->value))
            ->count();
    }

    public function reached(Hotel $hotel, ?CarbonInterface $now = null): bool
    {
        $cap = $this->cap($hotel);

        return $cap !== null && $this->used($hotel, $now) >= $cap;
    }

    /**
     * After a counted message: tell the hotel's admins and owner once a day
     * when the cap is near, and once when it is reached (FR-017, FR-019).
     */
    public function afterSend(Hotel $hotel, ?CarbonInterface $now = null): void
    {
        $now ??= now();
        $cap = $this->cap($hotel);

        if ($cap === null) {
            return;
        }

        $day = $now->copy()->setTimezone($this->timezone($hotel))->toDateString();

        $this->notices->threshold($hotel, $day, $this->used($hotel, $now), $cap, NotificationKind::AI_CAP_NEAR, NotificationKind::AI_CAP_REACHED);
    }

    /** The end of the hotel's local day, when a reached cap opens again. */
    public function resetsAt(Hotel $hotel, ?CarbonInterface $now = null): CarbonInterface
    {
        return $this->localDay($hotel, $now ?? now())[1];
    }

    /** @return array{0: Carbon, 1: Carbon} the hotel's local day, in UTC */
    private function localDay(Hotel $hotel, CarbonInterface $now): array
    {
        $local = Carbon::instance($now)->setTimezone($this->timezone($hotel));

        return [$local->copy()->startOfDay()->utc(), $local->copy()->endOfDay()->utc()];
    }

    private function timezone(Hotel $hotel): string
    {
        return $hotel->timezone ?: 'UTC';
    }
}
