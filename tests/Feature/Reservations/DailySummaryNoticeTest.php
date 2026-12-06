<?php

use App\Enums\Permission;
use App\Jobs\SendDailyNotificationSummariesJob;
use App\Models\Guest;
use App\Models\ProactiveMessage;
use App\Notifications\DailySummaryNotification;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
| Spec 037, N12 and N13 (FR-025): each hotel's morning summaries, at 08:00
| hotel time, once a day, only when there is something to report.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function dsRun(): void
{
    (new SendDailyNotificationSummariesJob)->handle(app(NotificationRecipients::class), app(StaffNotices::class));
}

function dsSkipped($hotel, string $at, string $reason = 'outside_window'): void
{
    $guest = Guest::create(['hotel_id' => $hotel->id, 'external_id' => 'ext-'.Str::random(6), 'channel' => 'booking_com']);

    (new ProactiveMessage)->forceFill([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'trigger' => 'mid_stay',
        'event_key' => 'k-'.Str::random(6),
        'due_at' => $at,
        'valid_until' => $at,
        'status' => 'skipped',
        'reason' => $reason,
        'created_at' => $at,
        'updated_at' => $at,
    ])->save();
}

it('lists today\'s arrivals without a room once, to the room assigners', function () {
    $this->travelTo('2026-12-06 08:10:00');
    [$hotel, $type, [$room]] = fdHotel(3);
    $assigner = fdEmployee($hotel, [Permission::RESERVATIONS_ASSIGN_ROOM]);
    $other = fdEmployee($hotel, [Permission::RESERVATIONS_VIEW]);
    $first = fdBook($hotel, $type, [null]);
    $second = fdBook($hotel, $type, [null]);
    fdBook($hotel, $type, [$room->id]);

    dsRun();
    dsRun();

    Notification::assertSentToTimes($assigner, DailySummaryNotification::class, 1);
    Notification::assertSentTo($assigner, DailySummaryNotification::class, function (DailySummaryNotification $n, array $channels) use ($first, $second) {
        return $channels === ['database']
            && $n->kind()->value === 'summary.arrivals_without_room'
            && $n->count === 2
            && collect($n->items)->pluck('id')->sort()->values()->all() === collect([$first->id, $second->id])->sort()->values()->all();
    });
    Notification::assertNotSentTo($other, DailySummaryNotification::class);
});

it('says nothing before 08:00 or when every arrival has a room', function () {
    [$hotel, $type, [$room]] = fdHotel(3);
    $assigner = fdEmployee($hotel, [Permission::RESERVATIONS_ASSIGN_ROOM]);

    $this->travelTo('2026-12-06 07:50:00');
    fdBook($hotel, $type, [null]);
    dsRun();
    Notification::assertNothingSent();

    $this->travelTo('2026-12-07 08:05:00');
    fdBook($hotel, $type, [$room->id]);
    dsRun();
    Notification::assertNotSentTo($assigner, DailySummaryNotification::class);
});

it('runs at the hotel\'s own 08:00', function () {
    $this->travelTo('2026-12-06 06:10:00');
    [$hotel, $type] = fdHotel(1, 'Africa/Cairo');
    $assigner = fdEmployee($hotel, [Permission::RESERVATIONS_ASSIGN_ROOM]);
    fdBook($hotel, $type, [null]);

    dsRun();

    Notification::assertSentTo($assigner, DailySummaryNotification::class);
});

it('counts yesterday\'s unsent guest messages by reason, for the recommendation readers', function () {
    $this->travelTo('2026-12-06 08:20:00');
    [$hotel] = fdHotel(1);
    $reader = fdEmployee($hotel, [Permission::RECOMMENDATIONS_VIEW]);
    dsSkipped($hotel, '2026-12-05 10:00:00');
    dsSkipped($hotel, '2026-12-05 18:00:00');
    dsSkipped($hotel, '2026-12-05 19:00:00', 'opted_out');
    dsSkipped($hotel, '2026-12-04 19:00:00');

    dsRun();

    Notification::assertSentTo($reader, DailySummaryNotification::class, fn (DailySummaryNotification $n) => $n->kind()->value === 'summary.proactive_skipped'
        && $n->count === 3
        && collect($n->items)->sortKeys()->all() === ['opted_out' => 1, 'outside_window' => 2]);
});

it('still sends the morning summary when the 08:00 run is late, and only once that day', function () {
    $this->travelTo('2026-12-06 10:40:00');
    [$hotel, $type] = fdHotel(2);
    $assigner = fdEmployee($hotel, [Permission::RESERVATIONS_ASSIGN_ROOM]);
    fdBook($hotel, $type, [null]);

    dsRun();
    $this->travelTo('2026-12-06 11:40:00');
    fdBook($hotel, $type, [null]);
    dsRun();

    Notification::assertSentToTimes($assigner, DailySummaryNotification::class, 1);
    Notification::assertSentTo($assigner, DailySummaryNotification::class, fn (DailySummaryNotification $n) => $n->count === 1);
});
