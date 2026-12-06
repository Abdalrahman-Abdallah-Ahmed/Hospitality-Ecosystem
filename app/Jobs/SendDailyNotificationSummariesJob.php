<?php

namespace App\Jobs;

use App\Enums\NotificationKind;
use App\Enums\ProactiveMessageStatus;
use App\Enums\QueueLane;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Models\Hotel;
use App\Models\ProactiveMessage;
use App\Models\Reservation;
use App\Notifications\DailySummaryNotification;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Each hotel's morning summaries (spec 037, N12 and N13, FR-025): today's
 * arrivals with no room assigned, to the holders of
 * reservations.assign_room, and yesterday's planned guest messages that
 * were not sent, to the holders of recommendations.view. In the inbox only,
 * and only when there is something to report.
 *
 * Runs hourly and acts for each hotel once a day, on the first run at or
 * after 08:00 local time, so a late or skipped run still sends that day's
 * summaries. A marker per hotel and date keeps later runs that day from
 * reporting again, and a receipt per hotel, date and user makes each
 * summary go out once even if the marker is lost.
 */
class SendDailyNotificationSummariesJob implements ShouldQueue
{
    use Queueable;

    public const HOUR = 8;

    /** Reservations named in one summary; the count covers the rest. */
    private const MAX_ITEMS = 50;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(NotificationRecipients $recipients, StaffNotices $notices): void
    {
        Hotel::query()
            ->where('is_active', true)
            ->notSuspended()
            ->orderBy('id')
            ->chunkById(100, function ($hotels) use ($recipients, $notices): void {
                foreach ($hotels as $hotel) {
                    $now = CarbonImmutable::now($hotel->timezone);

                    $done = "daily-summaries:{$hotel->id}:{$now->toDateString()}";

                    if ($now->hour < self::HOUR || Cache::has($done)) {
                        continue;
                    }

                    try {
                        TenantContext::runForHotel($hotel->id, function () use ($hotel, $now, $recipients, $notices) {
                            $this->arrivalsWithoutRoom($hotel, $now, $recipients, $notices);
                            $this->skippedMessages($hotel, $now, $recipients, $notices);
                        });
                        Cache::put($done, true, now()->addDays(2));
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    private function arrivalsWithoutRoom(Hotel $hotel, CarbonImmutable $now, NotificationRecipients $recipients, StaffNotices $notices): void
    {
        $arrivals = Reservation::query()
            ->whereDate('arrival_date', $now->toDateString())
            ->whereIn('status', [ReservationStatus::PENDING, ReservationStatus::CONFIRMED])
            ->whereHas('reservationRooms', fn ($line) => $line
                ->where('status', ReservationRoomStatus::RESERVED)
                ->whereNull('room_id'));

        $count = (clone $arrivals)->count();

        if ($count === 0) {
            return;
        }

        $items = $arrivals->orderBy('id')->limit(self::MAX_ITEMS)->get(['id', 'reservation_id'])
            ->map(fn (Reservation $reservation) => ['id' => $reservation->id, 'reference' => $reservation->reservation_id])
            ->all();

        $this->send(NotificationKind::SUMMARY_ARRIVALS_WITHOUT_ROOM, $hotel, $now->toDateString(), $count, $items, $recipients, $notices);
    }

    private function skippedMessages(Hotel $hotel, CarbonImmutable $now, NotificationRecipients $recipients, StaffNotices $notices): void
    {
        $yesterday = $now->subDay();

        $byReason = ProactiveMessage::query()
            ->where('status', ProactiveMessageStatus::SKIPPED)
            ->whereBetween('updated_at', [$yesterday->startOfDay()->utc(), $yesterday->endOfDay()->utc()])
            ->selectRaw('reason, count(*) as total')
            ->groupBy('reason')
            ->pluck('total', 'reason')
            ->map(fn ($total) => (int) $total)
            ->all();

        $count = array_sum($byReason);

        if ($count === 0) {
            return;
        }

        $this->send(NotificationKind::SUMMARY_PROACTIVE_SKIPPED, $hotel, $yesterday->toDateString(), $count, $byReason, $recipients, $notices);
    }

    /** @param  array<int|string, mixed>  $items */
    private function send(NotificationKind $kind, Hotel $hotel, string $date, int $count, array $items, NotificationRecipients $recipients, StaffNotices $notices): void
    {
        $notices->deliver(
            "{$kind->value}:{$hotel->id}:{$date}",
            $recipients->forKind($kind, $hotel->id),
            new DailySummaryNotification($kind, $hotel->id, $date, $count, $items),
        );
    }
}
