<?php

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

function smSales(): array
{
    return Sale::withoutGlobalScopes()->orderBy('receipt_number')->get()
        ->map(fn (Sale $sale) => [$sale->receipt_number, $sale->item, $sale->category->value, $sale->amount, $sale->currency, $sale->sold_at->toDateTimeString(), $sale->guest_id])->all();
}

it('gives the same sales from a POS export as from the template', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    slStay($hotel, $type, $rooms[0], '2026-09-08 14:00');
    $room = $rooms[0]->room_number;
    $admin = adminOfHotel($hotel);

    iuRun($admin, 'sales', slCsv([slRow('R-1', ['room_number' => $room]), slRow('R-2', ['amount' => '1,200.50'])]))->assertJsonPath('body.result.added', 2);
    $template = smSales();
    Sale::withoutGlobalScopes()->forceDelete();

    iuRun($admin, 'sales', imCsv(
        ['Check No', 'Description', 'Total', 'Closed At', 'Rm', 'Waiter'],
        [['R-1', 'Lunch', '12.50', '10/09/2026 1:00 PM', $room, 'Ali'], ['R-2', 'Lunch', '1,200.50', '10/09/2026 1:00 PM', '', 'Ali']],
    ), ['defaults' => ['category' => 'food_drinks']])
        ->assertJsonPath('body.result.added', 2)->assertJsonPath('body.result.matched_to_guests', 1)->assertJsonPath('body.result.ignored_columns', ['Waiter']);

    expect(smSales())->toBe($template);
});

it('matches the POS\'s own categories once, and remembers them', function () {
    $admin = adminOfHotel(avHotel());
    $file = fn (int $n) => slCsv([slRow("A{$n}", ['category' => 'Restaurant']), slRow("B{$n}", ['category' => 'BAR']), slRow("C{$n}", ['category' => 'Spa'])]);
    $names = fn (string $spa) => ['names' => array_map(fn (array $match) => ['field' => 'category', 'name' => $match[0], 'value' => $match[1]], [['restaurant', 'food_drinks'], ['Bar', 'food_drinks'], ['Spa', $spa]])];

    expect(iuErrors(iuRun($admin, 'sales', $file(1))))->toBe(['2 category', '3 category', '4 category']);
    iuRun($admin, 'sales', $file(1), $names('rooms'))->assertUnprocessable();
    iuRun($admin, 'sales', $file(1), $names('activities'))->assertJsonPath('body.result.added', 3);
    iuRun($admin, 'sales', $file(2))->assertJsonPath('body.result.added', 3)->assertJsonPath('body.result.matched_names.0.remembered', true);

    expect(Sale::withoutGlobalScopes()->where('category', 'activities')->count())->toBe(2);
    iuRun($admin, 'sales', $file(3), ['defaults' => ['category' => 'rooms'], 'columns' => ['receipt_number', 'item', null, 'amount', 'time']])->assertUnprocessable();
});

it('takes the time of sale from one column or from a date and a time', function (array $columns, bool $allowed) {
    $response = iuRun(adminOfHotel(avHotel()), 'sales', imCsv(['a', 'b', 'c', 'd', 'e', 'f', 'g'], [['R-1', 'Tea', 'other', '5', '2026-09-10 13:00', '10/09/2026', '13:00']]), ['columns' => ['receipt_number', 'item', 'category', 'amount', ...$columns]]);

    $allowed
        ? expect($response->json('body.result.added'))->toBe(1)->and(Sale::withoutGlobalScopes()->sole()->sold_at->toDateTimeString())->toBe('2026-09-10 13:00:00')
        : $response->assertUnprocessable()->assertJsonValidationErrors('columns');
})->with([
    'one' => [['time', null, null], true],
    'two' => [[null, 'date', 'clock_time'], true],
    'all' => [['time', 'date', 'clock_time'], false],
    'date only' => [[null, 'date', null], false],
    'none' => [[null, null, null], false],
]);

it('knows every column of the template in both languages', function (string $locale) {
    $columns = ['receipt_number', 'item', 'category', 'amount', 'time', 'currency', 'room_number', 'booking_code'];
    $header = array_map(fn (string $column) => __("words.sale_import_columns.{$column}", [], $locale), $columns);

    $screen = iuUpload(adminOfHotel(avHotel()), 'sales', imCsv($header, [array_fill(0, 8, 'x')]))->assertCreated()->json('body.screen');

    expect(array_column($screen['columns'], 'suggested_field'))->toBe($columns);
})->with(['en', 'ar']);
