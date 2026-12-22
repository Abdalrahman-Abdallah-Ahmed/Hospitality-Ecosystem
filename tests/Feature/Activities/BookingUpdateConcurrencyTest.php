<?php

use App\Jobs\SendBookingUpdateJob;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Services\Bookings\BookingUpdates;
use App\Services\BookingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| A booking changes while a worker takes its last message (spec 048, research
| R6). A second connection plays the worker, which needs committed rows, so
| this file uses DatabaseTruncation like BookingStatusConcurrencyTest.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    Queue::fake();
    config(['database.connections.pgsql_b' => config('database.connections.'.config('database.default'))]);
});

afterEach(function () {
    foreach ([DB::connection('pgsql_b'), DB::connection()] as $connection) {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    DB::purge('pgsql_b');
    $this->truncateTablesForAllConnections();
});

/** @return array{0: Booking, 1: BookingUpdate} a booking moved once, not yet sent */
function ucMoved(): array
{
    $hotel = avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->addDays(3)->toDateString(), 1, ['guest_id' => gsGuest($hotel)->id]);
    app(BookingService::class)->update($booking, ['scheduled_date' => now()->addDays(4)->toDateString()]);

    return [$booking, BookingUpdate::sole()];
}

it('makes the worker wait for the change, then find the message replaced', function () {
    [$booking, $first] = ucMoved();

    DB::transaction(function () use ($booking, $first) {
        app(BookingService::class)->update($booking, ['scheduled_date' => now()->addDays(5)->toDateString()]);

        $b = DB::connection('pgsql_b');
        $b->beginTransaction();
        $b->statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => $b->update("UPDATE booking_updates SET status = 'sending' WHERE batch_id = ? AND status = 'pending'", [$first->batch_id]))
            ->toThrow(QueryException::class, 'lock timeout');
        $b->rollBack();
    });

    expect(app(BookingUpdates::class)->claim($first->batch_id, SendBookingUpdateJob::STALE_CLAIM_MINUTES))->toBeEmpty()
        ->and(BookingUpdate::where('status', 'pending')->count())->toBe(1);
});

it('sends a second message when the first was already taken', function () {
    [$booking, $first] = ucMoved();
    DB::connection('pgsql_b')->table('booking_updates')->where('id', $first->id)->update(['status' => 'sending', 'claimed_at' => now()]);

    app(BookingService::class)->update($booking, ['scheduled_date' => now()->addDays(5)->toDateString()]);

    expect($first->fresh()->status->value)->toBe('sending')
        ->and(BookingUpdate::where('status', 'pending')->sole()->previous_schedule['date'])->toBe(now()->addDays(4)->toDateString());
    Queue::assertPushed(SendBookingUpdateJob::class, 2);
});
