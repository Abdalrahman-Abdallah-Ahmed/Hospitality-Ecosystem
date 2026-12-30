<?php

use App\Models\Booking;
use App\Models\EventLog;
use App\Models\MeterEvent;
use App\Models\Sale;
use App\Support\Sales\SaleImportTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

function slImport($hotel, array|UploadedFile $rows)
{
    return iuRun(adminOfHotel($hotel), 'sales', is_array($rows) ? slCsv($rows) : $rows);
}

/** The errors of a refused file as "row column", after checking nothing was saved. */
function slErrors($response): array
{
    $response->assertAccepted()->assertJsonPath('body.status', 'failed');
    expect(Sale::withoutGlobalScopes()->where('source', 'import')->count())->toBe(0);

    return array_map(fn (array $error) => "{$error['row']} {$error['column']}", $response->json('body.result.errors'));
}

it('adds every sale, matches guests, and adds nothing the second time', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    slStay($hotel, $type, $rooms[0], '2026-09-08 14:00');
    $rows = array_map(fn (int $i) => slRow("R-{$i}", ['room_number' => $i <= 185 ? $rooms[0]->room_number : '']), range(1, 200));

    slImport($hotel, $rows)->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 200)->assertJsonPath('body.result.matched_to_guests', 185)->assertJsonPath('body.result.skipped', 0);
    slImport($hotel, $rows)->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 0)->assertJsonPath('body.result.matched_to_guests', 0)->assertJsonPath('body.result.skipped', 200);

    expect(Sale::withoutGlobalScopes()->count())->toBe(200)
        ->and((float) Sale::withoutGlobalScopes()->sum('amount'))->toBe(2500.0)
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'sale.created')->count())->toBe(0)
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'hotel.sales_imported')->count())->toBe(2)
        ->and(MeterEvent::withoutGlobalScopes()->where('feature_code', 'transaction_rows_imported')->pluck('quantity')->all())->toEqual([200]);
});

it('lists every wrong row at once and saves nothing', function () {
    [$hotel, , $rooms] = fdHotel(1);

    $response = slImport($hotel, [
        slRow('R-1'),
        slRow('R-2', ['amount' => 'abc']),
        slRow('', ['item' => '']),
        slRow('R-4', ['category' => 'casino', 'time' => '2026-09-10', 'currency' => 'dollar', 'room_number' => 'X99']),
        slRow('R-5', ['time' => '2099-01-01 10:00', 'booking_code' => 'ZZZ-9999']),
    ]);

    expect(slErrors($response))->toBe([
        '3 amount', '4 receipt_number', '4 item', '5 category', '5 time', '5 currency', '5 room_number', '6 time', '6 booking_code',
    ]);
});

it('reads an amount as written or refuses it', function (string $amount, ?string $saved) {
    $hotel = avHotel();
    $response = slImport($hotel, [slRow('R-1', ['amount' => $amount])]);

    $saved === null
        ? expect(slErrors($response))->toBe(['2 amount'])
        : expect($response->assertJsonPath('body.status', 'imported') && Sale::withoutGlobalScopes()->sole()->amount === $saved)->toBeTrue();
})->with([['1,200.50', '1200.50'], ['1200.50', '1200.50'], ['1.200,50', null], ['12,50', null], ['EGP 500', null], ['-5', null], ['0', null]]);

it('reads the time in hotel time and refuses one that could mean something else', function (string $time, ?string $utc) {
    $hotel = avHotel('Asia/Riyadh');
    $response = slImport($hotel, [slRow('R-1', ['time' => $time])]);

    $utc === null
        ? expect(slErrors($response))->toBe(['2 time'])
        : expect($response->assertJsonPath('body.status', 'imported') && Sale::withoutGlobalScopes()->sole()->sold_at->toDateTimeString() === $utc)->toBeTrue();
})->with([['2026-09-10 15:00', '2026-09-10 12:00:00'], ['2026-09-10', null], ['10/09/2026 15:00', '2026-09-10 12:00:00'], ['13/13/2026 15:00', null], ['2026-02-31 15:00', null], ['2026-09-10 25:00', null]]);

it('reads spreadsheet cells: dates with a time, numbers, and receipts kept as text', function () {
    $hotel = avHotel('Asia/Riyadh');
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->fromArray(['Receipt Number', 'Item', 'Category', 'Amount', 'Time']);
    $sheet->setCellValueExplicit('A2', '000123', 's');
    $sheet->fromArray(['Dinner', 'Food & drinks', 1200.5, Date::PHPToExcel(new DateTime('2026-09-10 15:00', new DateTimeZone('UTC')))], null, 'B2');
    $path = tempnam(sys_get_temp_dir(), 'sales').'.xlsx';
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    slImport($hotel, new UploadedFile($path, 'sales.xlsx', null, null, true))->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 1);

    expect(Sale::withoutGlobalScopes()->sole())
        ->receipt_number->toBe('000123')
        ->category->value->toBe('food_drinks')
        ->amount->toBe('1200.50')
        ->and(Sale::withoutGlobalScopes()->sole()->sold_at->toDateTimeString())->toBe('2026-09-10 12:00:00');
});

it('keeps a CSV receipt exactly as written', function () {
    slImport(avHotel(), [slRow('12.10'), slRow('0077')])->assertJsonPath('body.status', 'imported');

    expect(Sale::withoutGlobalScopes()->orderBy('receipt_number')->pluck('receipt_number')->all())->toBe(['0077', '12.10']);
});

it('refuses a file it cannot use', function () {
    $admin = adminOfHotel(avHotel());

    iuRun($admin, 'sales', slCsv([['receipt_number' => 'R-1', 'item' => 'Tea', 'category' => 'food_drinks', 'time' => '2026-09-10 13:00']]))
        ->assertUnprocessable()->assertJsonPath('errors.columns.0', 'Map a column to Amount.');
    expect(iuErrors(iuRun($admin, 'sales', slCsv([slRow('', ['item' => '', 'category' => '', 'amount' => '', 'time' => ''])]))))->toBe(['']);
});

it('refuses more than 5,000 rows', function () {
    $message = iuRun(adminOfHotel(avHotel()), 'sales', slCsv(array_map(fn (int $i) => slRow("R-{$i}"), range(1, 5001))))
        ->assertUnprocessable()->json('errors.sheet.0');

    expect($message)->toContain('5,000');
});

it('refuses a receipt twice in one file, and skips one already imported even when voided', function () {
    $hotel = avHotel();
    expect(slErrors(slImport($hotel, [slRow('R-1'), slRow('R-1')])))->toBe(['2 receipt_number', '3 receipt_number']);

    makeSale($hotel, ['receipt_number' => 'R-1', 'voided' => true]);
    makeSale(avHotel(), ['receipt_number' => 'R-2']);

    slImport($hotel, [slRow('R-1'), slRow('R-1'), slRow('R-2')])->assertJsonPath('body.status', 'imported')
        ->assertJsonPath('body.result.added', 1)->assertJsonPath('body.result.skipped', 2);
});

it('gives a sale to whoever was in the room then, following room moves', function () {
    [$hotel, $type, $rooms] = fdHotel(2);
    [$old, $new] = [$rooms[0]->room_number, $rooms[1]->room_number];
    $stay = slStay($hotel, $type, $rooms[0], '2026-09-08 14:00', '2026-09-12 11:00');
    slMove($stay, $rooms[0], $rooms[1], '2026-09-10 10:00');

    slImport($hotel, [
        slRow('before', ['room_number' => $old, 'time' => '2026-09-09 20:00']),
        slRow('after-old-room', ['room_number' => $old, 'time' => '2026-09-11 20:00']),
        slRow('after-new-room', ['room_number' => $new, 'time' => '2026-09-11 20:00']),
        slRow('left', ['room_number' => $new, 'time' => '2026-09-12 12:00']),
    ])->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.matched_to_guests', 2);

    $guests = Sale::withoutGlobalScopes()->pluck('guest_id', 'receipt_number');
    expect($guests['before'])->toBe($stay->guest_id)
        ->and($guests['after-old-room'])->toBeNull()
        ->and($guests['after-new-room'])->toBe($stay->guest_id)
        ->and($guests['left'])->toBeNull();
});

it('matches guests by hotel time when the hotel is not in UTC', function () {
    [$hotel, $type, $rooms] = fdHotel(1, 'Asia/Riyadh');
    $stay = slStay($hotel, $type, $rooms[0], '2026-09-10 11:00');   // 14:00 at the hotel
    $row = fn (string $receipt, string $time) => slRow($receipt, ['room_number' => $rooms[0]->room_number, 'time' => $time]);

    slImport($hotel, [$row('early', '2026-09-10 13:30')])->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.matched_to_guests', 0);
    slImport($hotel, [$row('after', '2026-09-10 14:30')])->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.matched_to_guests', 1);

    expect(Sale::withoutGlobalScopes()->where('receipt_number', 'after')->value('guest_id'))->toBe($stay->guest_id);
});

it('pays the booking named by its code', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel, ['currency' => 'EUR']);

    slImport($hotel, [slRow('R-1', ['booking_code' => strtolower($booking->reference), 'category' => 'activities'])])
        ->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.matched_to_guests', 1);

    expect($booking->fresh()->activeSale)->currency->toBe('EUR')->guest_id->toBe($booking->guest_id)->amount->toBe('12.50');
});

it('refuses a booking code that cannot be paid', function () {
    $hotel = avHotel();
    $paid = slBooking($hotel);
    makeSale($hotel, ['booking_id' => $paid->id]);
    $euro = slBooking($hotel, ['currency' => 'EUR']);
    $twice = slBooking($hotel);
    $row = fn (string $receipt, Booking $booking, array $more = []) => slRow($receipt, ['booking_code' => $booking->reference, ...$more]);

    expect(slErrors(slImport($hotel, [
        $row('R-1', $paid),
        $row('R-2', slBooking($hotel, ['status' => 'cancelled'])),
        $row('R-3', slBooking($hotel, ['charge_model' => 'included'])),
        $row('R-4', $euro, ['currency' => 'USD']),
        $row('R-5', $twice),
        $row('R-6', $twice),
        $row('R-7', slBooking(avHotel())),
    ])))->toBe(array_map(fn (int $row) => "{$row} booking_code", range(2, 8)));
});

it('never matches another hotel\'s room or guest in an import', function () {
    [$hotel] = fdHotel(1);
    [$other, $type, $rooms] = fdHotel(1);
    $rooms[0]->forceFill(['room_number' => 'ONLY-B'])->saveQuietly();
    slStay($other, $type, $rooms[0], '2026-09-08 14:00');

    expect(slErrors(slImport($hotel, [slRow('R-1', ['room_number' => 'ONLY-B'])])))->toBe(['2 room_number']);
});

it('gives a template that imports once it is filled in', function () {
    $hotel = avHotel();
    fdGet($this, adminOfHotel($hotel), '/api/sales/import/template')->assertOk()->assertDownload('sales-template.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'template').'.xlsx';
    file_put_contents($path, Excel::raw(new SaleImportTemplate, Maatwebsite\Excel\Excel::XLSX));
    $book = IOFactory::load($path);
    expect($book->getSheetNames())->toBe(['Sales', 'How to fill']);
    foreach (array_values(slRow('000001')) as $i => $value) {
        $book->getSheet(0)->setCellValueExplicit([$i + 1, 2], $value, 's');
    }
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    slImport($hotel, new UploadedFile($path, 'sales-template.xlsx', null, null, true))->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 1);
});

it('refuses a rooms row, and does not offer the category', function () {
    $hotel = avHotel();

    $errors = slImport($hotel, [slRow('R-1', ['category' => 'rooms']), slRow('R-2', ['category' => 'casino'])])
        ->assertJsonPath('body.status', 'failed')->json('body.result.errors');

    expect(array_column($errors, 'message', 'row'))->toBe([
        2 => 'Record room payments on the reservation, with Mark as paid.',
        3 => 'The category must be one of: activities, food_drinks, other.',
    ])->and(json_encode((new SaleImportTemplate)->sheets()[1]->array()))->not->toContain('rooms')
        ->and(Sale::withoutGlobalScopes()->count())->toBe(0);
});

/*
| Arabic files (spec 053, stage 5)
*/

const SL_ARABIC = [
    'رقم الإيصال' => 'R-1', 'البند' => 'غداء', 'الفئة' => 'المأكولات والمشروبات', 'المبلغ' => '١٢٫٥٠',
    'وقت البيع' => '٢٠٢٦-٠٩-١٠ ١٣:٠٠', 'العملة' => '', 'رقم الغرفة' => '', 'رمز حجز النشاط' => '',
];

it('reads Arabic headings, categories and digits, whatever the screen\'s language', function (string $locale) {
    $this->withHeaders(['X-Locale' => $locale]);

    slImport(avHotel(), [SL_ARABIC])->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 1);

    expect(Sale::withoutGlobalScopes()->sole())
        ->receipt_number->toBe('R-1')->category->value->toBe('food_drinks')->amount->toBe('12.50')
        ->sold_at->toDateTimeString()->toBe('2026-09-10 13:00:00');
})->with(['ar', 'en']);

it('reads one sales file that mixes both languages', function () {
    slImport(avHotel(), [
        ['رقم الإيصال' => 'R-1', 'item' => 'Lunch', 'الفئة' => 'food_drinks', 'amount' => '5', 'وقت البيع' => '2026-09-10 13:00'],
        ['R-2', 'Dive', 'الأنشطة', '7', '2026-09-10 14:00'],
        ['R-3', 'Shirt', 'أخرى', '9', '2026-09-10 15:00'],
    ])->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 3);

    expect(Sale::withoutGlobalScopes()->orderBy('receipt_number')->get()->pluck('category.value')->all())->toBe(['food_drinks', 'activities', 'other']);
});

it('lists the problems in Arabic, with the same column codes', function () {
    $hotel = avHotel();
    $twice = slBooking($hotel);
    $this->withHeaders(['X-Locale' => 'ar']);
    // The import runs in the background, so it writes in its user's own language.
    adminOfHotel($hotel)->forceFill(['locale' => 'ar'])->save();

    $response = slImport($hotel, [
        slRow('', ['item' => '', 'category' => 'casino', 'amount' => 'abc', 'time' => 'noon', 'currency' => 'dollar']),
        slRow(str_repeat('9', 101).'x', ['item' => str_repeat('a', 256), 'category' => 'الغرف', 'time' => '2099-01-01 10:00', 'room_number' => 'X99', 'booking_code' => 'ZZZ-9999']),
        slRow('R-1', ['booking_code' => $twice->reference]),
        slRow('R-1', ['booking_code' => $twice->reference]),
        slRow('R-2', ['booking_code' => slBooking($hotel, ['currency' => 'EUR'])->reference, 'currency' => 'USD']),
    ]);

    expect(slErrors($response))->toContain('2 receipt_number', '2 category', '3 item', '3 category', '4 booking_code', '6 booking_code');
    $messages = collect($response->json('body.result.errors'))->pluck('message');
    expect($messages->reject(fn (string $message) => isArabic($message))->all())->toBe([])
        ->and($messages->contains(fn (string $message) => str_contains($message, 'المأكولات والمشروبات')))->toBeTrue();

    $missing = slImport($hotel, [['item' => 'Tea', 'category' => 'other', 'amount' => '1', 'time' => '2026-09-10 13:00']])->assertUnprocessable()->json('errors.columns.0');
    expect($missing)->toContain('رقم الإيصال')->not->toContain('receipt_number');
});

it('gives an Arabic template, right to left, that imports once it is filled in', function () {
    $hotel = avHotel();
    $this->withHeaders(['X-Locale' => 'ar']);

    $file = fdGet($this, adminOfHotel($hotel), '/api/sales/import/template')->assertOk()->assertDownload('sales-template.xlsx')->baseResponse->getFile()->getPathname();
    $path = tempnam(sys_get_temp_dir(), 'template').'.xlsx';
    copy($file, $path);
    $book = IOFactory::load($path);
    $guide = $book->getSheet(1)->toArray();

    expect($book->getSheetNames())->toBe(['المبيعات', 'طريقة التعبئة'])
        ->and($book->getSheet(0)->getRightToLeft())->toBeTrue()
        ->and($book->getSheet(1)->getRightToLeft())->toBeTrue()
        ->and($book->getSheet(0)->rangeToArray('A1:H1')[0])->toBe(array_keys(SL_ARABIC))
        ->and($guide)->toHaveCount(9)
        ->and(array_filter(array_merge(...$guide), fn (string $text) => ! isArabic($text)))->toBe([]);

    foreach (array_values(SL_ARABIC) as $i => $value) {
        $book->getSheet(0)->setCellValueExplicit([$i + 1, 2], $value, 's');
    }
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    slImport($hotel, new UploadedFile($path, 'sales-template.xlsx', null, null, true))->assertJsonPath('body.status', 'imported')->assertJsonPath('body.result.added', 1);
});
