<?php

use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Hotel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

function aiHotel(string $currency = 'EGP'): Hotel
{
    $hotel = avHotel();
    $hotel->update(['currency' => $currency]);

    return $hotel;
}

function aiImport(Hotel $hotel, array $header, array $rows, array $changes = [], string $action = 'import')
{
    return iuRun(adminOfHotel($hotel), 'activities', imCsv($header, $rows), $changes, $action);
}

function aiCategory(Hotel $hotel, string $name): ActivityCategory
{
    return ActivityCategory::create(['hotel_id' => $hotel->id, 'name' => $name]);
}

function aiActivity(Hotel $hotel, string $name = 'Dive'): Activity
{
    return Activity::withoutGlobalScopes()->where('hotel_id', $hotel->id)->where('name', $name)->sole();
}

it('adds a price list, active and in the hotel\'s currency', function () {
    Notification::fake();
    $hotel = aiHotel();
    $sea = aiCategory($hotel, 'Sea');

    $response = aiImport($hotel, ['Excursion', 'Rate', 'Type', 'Capacity'], array_map(fn (int $i) => ["Trip {$i}", $i * 10, 'sea', 20], range(1, 30)))
        ->assertJsonPath('body.status', 'imported');

    expect($response->json('body.result'))->toMatchArray(['added' => 30, 'without_hours' => 30, 'bookings_affected' => 0, 'assumed' => ['decimal_mark']])
        ->and(aiActivity($hotel, 'Trip 3'))->price->toBe('30.00')->currency->toBe('EGP')->is_active->toBeTrue()->category_id->toBe($sea->id)->daily_capacity->toBe(20)->operating_hours->toBeNull()
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'activity.created')->count())->toBe(30)
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'hotel.activities_imported')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('reads a price in the hotel\'s currency or refuses it', function (string $price, ?string $saved, ?string $mark = null) {
    $hotel = aiHotel();
    $response = aiImport($hotel, ['name', 'price'], [['Dive', $price]], ['decimal_mark' => $mark]);

    $saved === null
        ? expect(iuErrors($response))->toBe(['2 price'])
        : expect($response->json('body.result.added'))->toBe(1)->and(aiActivity($hotel)->price)->toBe($saved);
})->with([
    ['0', '0.00'], ['EGP 100', '100.00'], ['100 egp', '100.00'], ['1,200.50', '1200.50'], ['1.200,50', '1200.50', 'comma'], ['1,20', '1.20', 'comma'], ['1,200', null, 'comma'],
    ['', null], ['USD 100', null], ['1.200,50', null], ['-5', null], ['1,200.50', null, 'comma'],
]);

it('says which formats it assumed', function () {
    $hotel = aiHotel();
    $row = [['Dive', '5', '03/04/2027']];
    $from = fn () => aiActivity($hotel)->available_from->toDateString();

    aiImport($hotel, ['name', 'price', 'from'], $row)->assertJsonPath('body.result.assumed', ['date_order', 'decimal_mark']);
    expect($from())->toBe('2027-04-03');

    aiImport($hotel, ['name', 'price', 'from'], $row, ['date_order' => 'month_first', 'decimal_mark' => 'dot'])->assertJsonPath('body.result.assumed', []);
    expect($from())->toBe('2027-03-04');
});

it('asks which category is meant when a name is unknown or two share it', function () {
    $hotel = aiHotel();
    [$a, $b] = [aiCategory($hotel, 'Tours'), aiCategory($hotel, 'tours')];
    $rows = [['Dive', '5', 'Tours'], ['Yoga', '6', 'Wellness'], ['Walk', '0', '']];
    $names = [['field' => 'category', 'name' => 'Tours', 'value' => $b->id], ['field' => 'category', 'name' => 'wellness', 'value' => $a->id]];

    $response = aiImport($hotel, ['name', 'price', 'category'], $rows);
    expect(iuErrors($response))->toBe(['2 category', '3 category'])->and(array_column($response->json('body.result.unknown_names'), 'name'))->toBe(['Tours', 'Wellness']);

    aiImport($hotel, ['name', 'price', 'category'], $rows, ['names' => $names])->assertJsonPath('body.result.added', 3);
    expect(aiActivity($hotel)->category_id)->toBe($b->id)->and(aiActivity($hotel, 'Yoga')->category_id)->toBe($a->id)->and(aiActivity($hotel, 'Walk')->category_id)->toBeNull();
});

it('reads fixed choices by code or name in either language', function (array $row) {
    $hotel = aiHotel();

    aiImport($hotel, ['name', 'price', 'price_basis', 'audience', 'active'], [['Dive', '5', ...$row]])->assertJsonPath('body.result.added', 1);

    expect(aiActivity($hotel))->price_basis->value->toBe('per_booking')->audience->value->toBe('adults_only')->is_active->toBeFalse();
})->with([[['per_booking', 'adults_only', 'no']], [['Per Booking', 'Adults Only', 'FALSE']], [['للحجز', 'البالغون فقط', 'لا']]]);

it('reads the yes and no cells of a spreadsheet', function () {
    $hotel = aiHotel();

    iuRun(adminOfHotel($hotel), 'activities', iuBook(['A' => [['name', 'price', 'active'], ['Dive', 5, false], ['Yoga', 5, true]]]))->assertJsonPath('body.result.added', 2);

    expect(aiActivity($hotel)->is_active)->toBeFalse()->and(aiActivity($hotel, 'Yoga')->is_active)->toBeTrue();
});

it('lists every wrong value at once', function () {
    $hotel = aiHotel();

    $response = aiImport($hotel, ['name', 'price', 'price_basis', 'audience', 'active', 'from', 'until', 'days', 'capacity'], [
        ['Dive', '5', 'per_week', 'pets', 'maybe', '31/02/2027', '', 'two', '1.5'],
        ['Yoga', '5', '', '', '', '2027-05-02', '2027-05-01', '31', '0'],
        ['', '5', '', '', '', '', '', '', ''],
        ['Walk', '5', '', '', '', '', '', '', ''],
        ['walk ', '5', '', '', '', '', '', '', ''],
        [str_repeat('n', 256), '5', '', '', '', '', '', '', ''],
    ]);

    expect(iuErrors($response))->toEqualCanonicalizing([
        '2 price_basis', '2 audience', '2 is_active', '2 available_from', '2 duration_days', '2 daily_capacity',
        '3 available_until', '3 duration_days', '3 daily_capacity', '4 name', '5 name', '6 name', '7 name',
    ])->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('changes prices only, and keeps what an empty cell leaves out', function () {
    $hotel = aiHotel();
    $hours = ['monday' => [['start' => '09:00', 'end' => '12:00']]];
    foreach (range(1, 25) as $i) {
        abActivity($hotel, ['name' => "Trip {$i}", 'price' => 10, 'description' => 'Old', 'operating_hours' => $hours]);
    }
    $rows = [...array_map(fn (int $i) => ["trip {$i}", 20, ''], range(1, 24)), ['Trip 25', '', '']];

    aiImport($hotel, ['name', 'price', 'description'], $rows, action: 'check')->assertJsonPath('body.result.updated', 24)->assertJsonPath('body.result.unchanged', 1);
    aiImport($hotel, ['name', 'price', 'description'], $rows)->assertJsonPath('body.result.updated', 24)->assertJsonPath('body.result.without_hours', 0);
    aiImport($hotel, ['name', 'price', 'description'], $rows)->assertJsonPath('body.result.updated', 0)->assertJsonPath('body.result.unchanged', 25);

    expect(aiActivity($hotel, 'Trip 1'))->price->toBe('20.00')->description->toBe('Old')->operating_hours->toEqual($hours)
        ->and(aiActivity($hotel, 'Trip 25')->price)->toBe('10.00')
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'activity.updated')->count())->toBe(24);
});

it('applies one category to the whole file, existing activities too', function () {
    $hotel = aiHotel();
    abActivity($hotel, ['name' => 'Dive']);
    $sea = aiCategory($hotel, 'Sea');

    aiImport($hotel, ['name', 'price'], [['Dive', ''], ['Yoga', '5']], ['defaults' => ['category' => $sea->id]])
        ->assertJsonPath('body.result.updated', 1)->assertJsonPath('body.result.added', 1);

    expect(aiActivity($hotel)->category_id)->toBe($sea->id);
});

it('moves an activity to the main currency when the file has a price, also the same number', function () {
    $hotel = aiHotel('USD');
    abActivity($hotel, ['name' => 'Dive', 'price' => 100, 'currency' => 'USD']);
    abActivity($hotel, ['name' => 'Yoga', 'price' => 100, 'currency' => 'USD']);
    $hotel->update(['currency' => 'EGP']);

    aiImport($hotel, ['name', 'price', 'description'], [['Dive', '100', ''], ['Yoga', '', 'New']])->assertJsonPath('body.result.updated', 2);

    expect(aiActivity($hotel))->price->toBe('100.00')->currency->toBe('EGP')->and(aiActivity($hotel, 'Yoga')->currency)->toBe('USD');
});

it('refuses a name two activities have, and adds one whose name was deleted', function () {
    $hotel = aiHotel();
    abActivity($hotel, ['name' => 'Dive']);
    abActivity($hotel, ['name' => 'DIVE']);
    abActivity($hotel, ['name' => 'Yoga'])->delete();

    expect(iuErrors(aiImport($hotel, ['name', 'price'], [['Dive', '5'], ['Yoga', '5']])))->toBe(['2 name']);
    aiImport($hotel, ['name', 'price'], [['Yoga', '5']])->assertJsonPath('body.result.added', 1);
    expect(Activity::withoutGlobalScopes()->where('name', 'Yoga')->whereNull('deleted_at')->count())->toBe(1);
});

it('says how many bookings a change leaves without a place, and changes none', function () {
    $hotel = aiHotel();
    $dive = abActivity($hotel, ['name' => 'Dive']);
    $booking = abBook($hotel, $dive, now()->addDays(10)->toDateString());
    abBook($hotel, $dive, now()->addDays(2)->toDateString());

    aiImport($hotel, ['name', 'until'], [['Dive', now()->addDays(5)->toDateString()]])
        ->assertJsonPath('body.result.updated', 1)->assertJsonPath('body.result.bookings_affected', 1);

    expect(Booking::withoutGlobalScopes()->find($booking->id)->status)->toBe($booking->status);
});

it('reads the result of a formula, on the screen and in the import', function () {
    $hotel = aiHotel();
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([['name', 'net', 'price'], ['Dive', 100, '=B2*1.1']]);
    $path = tempnam(sys_get_temp_dir(), 'formula').'.xlsx';
    IOFactory::createWriter($book, 'Xlsx')->save($path);
    $file = new UploadedFile($path, 'prices.xlsx', null, null, true);

    expect(iuUpload(adminOfHotel($hotel), 'activities', $file)->json('body.screen.columns.2.samples.0'))->toBe('110');
    iuRun(adminOfHotel($hotel), 'activities', $file)->assertJsonPath('body.result.added', 1);

    expect(aiActivity($hotel)->price)->toBe('110.00');
});
