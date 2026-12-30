<?php

use App\Exceptions\DomainRuleException;
use App\Models\Reservation;
use App\Models\Sale;
use App\Services\Sales\SaleService;
use App\Support\Import\Kinds\ImportInput;
use App\Support\Import\Kinds\SaleImport;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Two people at once (spec 049). A second connection plays the other desk and
| needs committed rows, so this file truncates like BookingStatusConcurrencyTest.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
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

/** Whether the work had to wait for a lock the other desk holds. */
function slWaits(callable $work): bool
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

function slInsertAtOtherDesk($hotel, array $attributes): void
{
    DB::connection('pgsql_b')->table('sales')->insert([
        'id' => (string) Str::uuid7(), 'hotel_id' => $hotel->id, 'item' => 'Dive', 'category' => 'activities', 'amount' => 60,
        'currency' => 'USD', 'sold_at' => now(), 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(), ...$attributes,
    ]);
}

it('pays a booking once when two desks do it at the same moment', function () {
    $hotel = avHotel();
    $user = adminOfHotel($hotel);
    $booking = slBooking($hotel);
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->select('select id from bookings where id = ? for update', [$booking->id]);
    slInsertAtOtherDesk($hotel, ['booking_id' => $booking->id]);

    expect(slWaits(fn () => app(SaleService::class)->payBooking($booking->fresh(), $user)))->toBeTrue();
    $b->commit();

    expect(fn () => app(SaleService::class)->payBooking($booking->fresh(), $user))->toThrow(DomainRuleException::class, 'already paid')
        ->and(Sale::withoutGlobalScopes()->count())->toBe(1);
});

it('never records a payment on a booking cancelled at the same moment', function () {
    $hotel = avHotel();
    $user = adminOfHotel($hotel);
    $booking = slBooking($hotel);
    $stale = $booking->fresh();
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->table('bookings')->where('id', $booking->id)->update(['status' => 'cancelled']);

    expect(slWaits(fn () => app(SaleService::class)->payBooking($stale, $user)))->toBeTrue();
    $b->commit();

    expect(fn () => app(SaleService::class)->payBooking($stale, $user))->toThrow(DomainRuleException::class, 'cancelled')
        ->and(Sale::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps the first reason when two people void one sale', function () {
    $hotel = avHotel();
    $user = adminOfHotel($hotel);
    $sale = makeSale($hotel);
    $stale = $sale->fresh();
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->table('sales')->where('id', $sale->id)->update(['voided_at' => now(), 'void_reason' => 'First']);

    expect(slWaits(fn () => app(SaleService::class)->void($stale, $user, 'Second')))->toBeTrue();
    $b->commit();

    expect(fn () => app(SaleService::class)->void($stale, $user, 'Second'))->toThrow(DomainRuleException::class, 'already voided')
        ->and($sale->fresh()->void_reason)->toBe('First');
});

it('saves nothing when a receipt or booking in the file was taken after it was checked', function () {
    $hotel = avHotel();
    $user = adminOfHotel($hotel);
    $booking = slBooking($hotel);
    $service = app(SaleService::class);

    $byReceipt = app(SaleImport::class)->check(new ImportInput($hotel, [2 => slRow('R-1'), 3 => slRow('R-2')]));
    $byBooking = app(SaleImport::class)->check(new ImportInput($hotel, [2 => slRow('R-3'), 3 => slRow('R-4', ['booking_code' => $booking->reference])]));
    expect($byReceipt->errors())->toBe([])->and($byBooking->errors())->toBe([]);

    slInsertAtOtherDesk($hotel, ['receipt_number' => 'R-2']);
    slInsertAtOtherDesk($hotel, ['booking_id' => $booking->id]);

    foreach ([$byReceipt, $byBooking] as $file) {
        try {
            $service->import($hotel, $user, $file->writes, 0);
            $this->fail('The import should have been refused.');
        } catch (DomainRuleException $e) {
            expect($e->status)->toBe(409);
        }
    }

    expect(Sale::withoutGlobalScopes()->where('source', 'import')->count())->toBe(0);
});

// Reservation payments (spec 051)

/** A reservation worth 600 with 200 already paid. */
function slPartlyPaid(): array
{
    [$hotel, $type] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [null], ['reservation_value' => 600]);
    makeSale($hotel, ['reservation_id' => $reservation->id, 'amount' => 200]);

    return [$hotel, $reservation->fresh()];
}

it('pays the last of a reservation once when two desks do it at the same moment', function () {
    [$hotel, $reservation] = slPartlyPaid();
    $user = adminOfHotel($hotel);
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->select('select id from reservations where id = ? for update', [$reservation->id]);
    slInsertAtOtherDesk($hotel, ['reservation_id' => $reservation->id, 'category' => 'rooms', 'amount' => 400, 'covered_amount' => 400, 'covered_currency' => 'USD']);

    expect(slWaits(fn () => app(SaleService::class)->payReservation($reservation, $user)))->toBeTrue();
    $b->commit();

    expect(fn () => app(SaleService::class)->payReservation($reservation, $user))->toThrow(DomainRuleException::class, 'Nothing is left')
        ->and((float) Sale::withoutGlobalScopes()->sum('amount'))->toBe(600.0);
});

it('decides a payment on what was committed while it waited', function (array $change, string $refused) {
    [$hotel, $reservation] = slPartlyPaid();
    $user = adminOfHotel($hotel);
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->table('reservations')->where('id', $reservation->id)->update($change);

    expect(slWaits(fn () => app(SaleService::class)->payReservation($reservation, $user, 400)))->toBeTrue();
    $b->commit();

    expect(fn () => app(SaleService::class)->payReservation($reservation, $user, 400))->toThrow(Exception::class, $refused)
        ->and(Sale::withoutGlobalScopes()->count())->toBe(1);
})->with([
    'cancelled' => [['status' => 'cancelled'], 'cancelled'],
    'value lowered' => [['reservation_value' => 300], 'Only 100.00 USD is left to pay.'],
]);

it('never covers more than the value when two currencies are paid at once', function () {
    [$hotel, $reservation] = slPartlyPaid();
    $hotel->update(['accepted_currencies' => ['EUR']]);
    $user = adminOfHotel($hotel);
    $reservation = $reservation->fresh();
    $b = DB::connection('pgsql_b');
    $b->beginTransaction();
    $b->select('select id from reservations where id = ? for update', [$reservation->id]);
    slInsertAtOtherDesk($hotel, ['reservation_id' => $reservation->id, 'category' => 'rooms', 'amount' => 360, 'currency' => 'EUR', 'covered_amount' => 400, 'covered_currency' => 'USD']);
    $pay = fn () => app(SaleService::class)->payReservation($reservation, $user, amount: 100, currency: 'EUR', covered: 100);

    expect(slWaits($pay))->toBeTrue();
    $b->commit();

    expect($pay)->toThrow(DomainRuleException::class, 'Nothing is left')
        ->and((float) Sale::withoutGlobalScopes()->sum('covered_amount'))->toBe(600.0);
});
