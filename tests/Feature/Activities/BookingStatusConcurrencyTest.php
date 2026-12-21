<?php

use App\Enums\BookingStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\MeterEvent;
use App\Services\BookingCancellationService;
use App\Services\BookingService;
use App\Services\Reservations\ReservationCommands;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
| A booking's status is decided on the row as it is now, never on the copy a
| caller loaded (spec 046, FR-011). A second connection plays the other desk,
| which needs committed rows, so this file uses DatabaseTruncation like
| BookingCapacityConcurrencyTest.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    config(['database.connections.pgsql_b' => config('database.connections.'.config('database.default'))]);
});

afterEach(function () {
    // Both desks: a failed test may leave either one inside a transaction,
    // and truncating would wait for its locks forever.
    foreach ([DB::connection('pgsql_b'), DB::connection()] as $connection) {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    DB::purge('pgsql_b');
    $this->truncateTablesForAllConnections();
});

/**
 * Runs `$work` with a short lock timeout and says whether it had to wait.
 */
function abWaits(callable $work): bool
{
    try {
        DB::transaction(function () use ($work) {
            DB::statement("SET LOCAL lock_timeout = '500ms'");
            $work();
        });
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');

        return true;
    }

    return false;
}

it('always ends cancelled when a booking is confirmed and cancelled from outdated copies', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel);
    $date = now()->addDays(3)->toDateString();
    $service = app(BookingService::class);

    foreach (range(1, 100) as $attempt) {
        $booking = abBook($hotel, $activity, $date);
        [$confirming, $cancelling] = [$booking->fresh(), $booking->fresh()];

        $confirm = function () use ($service, $confirming) {
            try {
                $service->confirm($confirming);
            } catch (RuntimeException $e) {
                expect($e->getMessage())->toContain('cancelled');
            }
        };
        $cancel = fn () => $service->cancel($cancelling, 'Changed plans');

        $attempt % 2 === 0 ? [$confirm(), $cancel()] : [$cancel(), $confirm()];

        expect($booking->fresh()->status)->toBe(BookingStatus::CANCELLED);
    }
});

it('waits for the other desk, then decides on what it saved', function () {
    $hotel = avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->addDays(3)->toDateString());
    $stale = $booking->fresh();

    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->table('bookings')->where('id', $booking->id)->update(['status' => 'cancelled']);

    expect(abWaits(fn () => app(BookingService::class)->confirm($stale)))->toBeTrue();

    $b->commit();

    expect(fn () => app(BookingService::class)->confirm($stale))->toThrow(RuntimeException::class, 'cancelled')
        ->and($booking->fresh()->status)->toBe(BookingStatus::CANCELLED);
});

it('refuses to edit a booking cancelled since it was opened', function () {
    $hotel = avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->addDays(3)->toDateString());
    $stale = $booking->fresh();
    app(BookingService::class)->cancel($booking, 'Changed plans');

    expect(fn () => app(BookingService::class)->update($stale, ['pax' => 2]))->toThrow(RuntimeException::class, 'cancelled')
        ->and($booking->fresh()->pax)->toBe(1);
});

it('records and counts attendance once when two people mark it', function () {
    $hotel = avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->toDateString());
    [$first, $second] = [$booking->fresh(), $booking->fresh()];
    $service = app(BookingService::class);

    $service->realise($first);
    $at = $booking->fresh()->realised_at;
    $this->travel(5)->minutes();
    $service->realise($second);

    expect($booking->fresh()->realised_at->equalTo($at))->toBeTrue()
        ->and($second->status)->toBe(BookingStatus::REALISED)
        ->and(MeterEvent::withoutGlobalScopes()->where('feature_code', 'bookings_realised')->count())->toBe(1);
});

it('locks the booking before the guest\'s request, so approving cannot deadlock with a direct cancel', function () {
    $hotel = avHotel();
    $booking = abBook($hotel, abActivity($hotel), now()->addDays(3)->toDateString());
    $service = app(BookingCancellationService::class);
    ['task' => $task] = $service->request($booking, Guest::withoutGlobalScope('hotel')->find($booking->guest_id), null);

    // The other desk is cancelling directly: it holds the booking and will
    // want the request next. Approving must wait at the booking, holding
    // nothing the other desk needs.
    foreach (['approve', 'decline'] as $answer) {
        $b = DB::connection('pgsql_b');
        $b->beginTransaction();
        $b->select('select id from bookings where id = ? for update', [$booking->id]);

        DB::beginTransaction();
        DB::statement("SET LOCAL lock_timeout = '500ms'");

        try {
            $service->{$answer}($booking->fresh(), 'No');
            $this->fail('It should have waited for the booking.');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('55P03')
                ->and($e->getSql())->toContain('"bookings"');
        }

        DB::rollBack();
        $b->select('select id from tasks where id = ? for update nowait', [$task->id]);
        $b->rollBack();
    }
});

it('never leaves a live booking on a reservation cancelled while it was being saved', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    $activity = abActivity($hotel);
    $date = now()->addDay()->toDateString();
    $data = ['guest_id' => $reservation->guest_id, 'reservation_id' => $reservation->id];

    // The cancellation holds the reservation: the booking waits for it.
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->select('select id from reservations where id = ? for update', [$reservation->id]);

    expect(abWaits(fn () => abBook($hotel, $activity, $date, 1, $data)))->toBeTrue();

    $b->table('reservations')->where('id', $reservation->id)->update(['status' => 'cancelled']);
    $b->commit();

    expect(fn () => abBook($hotel, $activity, $date, 1, $data))->toThrow(DomainRuleException::class)
        ->and(Booking::withoutGlobalScope('hotel')->count())->toBe(0);
});

it('waits for an edit in progress before cancelling the booking with its reservation', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    $booking = abBook($hotel, abActivity($hotel), now()->addDay()->toDateString(), 1, [
        'guest_id' => $reservation->guest_id, 'reservation_id' => $reservation->id,
    ]);

    // The edit holds the booking and needs nothing the cancellation holds.
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->table('bookings')->where('id', $booking->id)->update(['pax' => 3]);

    expect(abWaits(fn () => app(ReservationCommands::class)->cancel($reservation->fresh())))->toBeTrue();

    $b->commit();
    app(ReservationCommands::class)->cancel($reservation->fresh());

    expect($booking->fresh())->status->toBe(BookingStatus::CANCELLED)->pax->toBe(3);
});
