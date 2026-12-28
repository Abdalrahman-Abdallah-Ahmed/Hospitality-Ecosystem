<?php

use App\Enums\ImportDateOrder;
use App\Enums\ImportDecimalMark;
use App\Enums\ImportRowOutcome;
use App\Enums\ImportStatus;
use App\Enums\ReservationStatus;
use App\Jobs\PrepareReservationImportJob;
use App\Jobs\WriteReservationImportJob;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationImport;
use App\Models\User;
use App\Support\Import\Reservations\ImportColumnSuggester;
use App\Support\Import\Reservations\ImportFileReader;
use App\Support\Import\Reservations\RowNormalizer;
use App\Support\Localization\Labels;
use App\Support\Localization\Locale;
use App\Support\Localization\Words;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

/*
| Spec 053, stage 5: files with Arabic headings and values, and problems
| written in the uploader's language although a worker writes them.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
    Notification::fake();
});

const AR_HEADER = ['رقم الحجز', 'هاتف النزيل', 'اسم النزيل', 'تاريخ الوصول', 'تاريخ المغادرة', 'الحالة'];

/** @return array{0: User, 1: Hotel} an admin who reads Arabic, in an English hotel */
function arUploader(): array
{
    [$admin, $hotel] = imHotel();
    $admin->forceFill(['locale' => 'ar'])->save();

    return [$admin->fresh(), $hotel];
}

/** The field a heading is read as, or null. */
function arField(string $heading): ?string
{
    return (new ImportColumnSuggester)->suggest([$heading], null)[0];
}

function arNormalize(array $values, ImportDecimalMark $decimalMark = ImportDecimalMark::AUTO)
{
    return (new RowNormalizer)->normalize(2, $values, ImportDateOrder::DAY_FIRST, new Hotel(['country_code' => 'EG', 'timezone' => 'UTC']), $decimalMark);
}

it('reads Arabic headings, statuses and digits', function () {
    [$admin, $hotel] = arUploader();

    $import = imImport($this, $admin, imCsv([...AR_HEADER, 'عدد البالغين', 'قيمة الحجز'], [
        ['RES-1', '٠١٠٠٥٥٥٠١٠٠', 'منى علي', '٠١/٠٩/٢٠٢٥', '٠٤/٠٩/٢٠٢٥', 'تم تسجيل المغادرة', '٢', '١٢٠٠٫٥٠'],
        ['RES-2', '+201005550200', 'Bob Ray', '2025-09-02', '2025-09-05', 'ملغى', '1', '99.50'],
    ]));
    $saved = Reservation::where('hotel_id', $hotel->id)->with('guest')->get()->keyBy('reservation_id');

    expect($import->imported)->toBe(2)
        ->and($import->unrecognized_columns)->toBe([])
        ->and($saved['RES-1']->status)->toBe(ReservationStatus::CHECKED_OUT)
        ->and($saved['RES-1']->arrival_date->toDateString())->toBe('2025-09-01')
        ->and($saved['RES-1']->adults)->toBe(2)
        ->and((float) $saved['RES-1']->reservation_value)->toBe(1200.5)
        ->and($saved['RES-1']->guest->phone_number)->toBe('+201005550100')
        ->and($saved['RES-1']->guest->first_name)->toBe('منى')
        ->and($saved['RES-2']->status)->toBe(ReservationStatus::CANCELLED);
});

it('reads one file that mixes both languages', function () {
    [$admin] = arUploader();

    $import = imImport($this, $admin, imCsv(['Reservation Number', 'هاتف النزيل', 'Arrival Date', 'تاريخ المغادرة', 'Status'], [
        ['RES-1', '+201005550100', '2030-09-01', '2030-09-04', 'مؤكد'],
        ['RES-2', '+201005550200', '2030-09-01', '2030-09-04', 'confirmed'],
    ]));

    expect($import->imported)->toBe(2)->and($import->unrecognized_columns)->toBe([]);
});

it('recognises every Arabic export heading whose English one has a field, and every field name', function () {
    $columns = (require lang_path('ar/labels.php'))['exports']['columns'];

    foreach ($columns as $english => $arabic) {
        if (arField($english) !== null) {
            expect(arField($arabic))->toBe(arField($english), $arabic);
        }
    }

    foreach (config('reservation_import.canonical_columns') as $field) {
        expect(arField(Locale::as('ar', fn () => Labels::importField($field))))->toBe($field);
    }
});

it('writes every Arabic heading as the file reader returns it', function () {
    foreach (array_keys(config('reservation_import.header_synonyms')) as $heading) {
        expect(ImportFileReader::normalizeHeader($heading))->toBe($heading);
    }
});

it('reads every Arabic status an export writes', function () {
    foreach (ReservationStatus::cases() as $status) {
        expect(arNormalize(['status' => Locale::as('ar', fn () => Words::status($status))])->status)->toBe($status);
    }
});

it('reads Arabic yes and no', function (string $value, bool $primary) {
    expect(arNormalize(['guest_phone' => '+201005550100', 'is_primary' => $value])->guests[0]['is_primary'])->toBe($primary);
})->with([['نعم', true], ['رئيسي', true], ['أساسي', true], ['لا', false]]);

it('reads an Arabic word however it is typed', function () {
    expect(arField('الاسم الأول'))->toBe('guest_first_name')
        ->and(arField('الاسم الاول'))->toBe('guest_first_name')
        ->and(arField('معرّف النزيل'))->toBe('guest_external_id')
        ->and(arNormalize(['status' => 'مؤكّد'])->status)->toBe(ReservationStatus::CONFIRMED)
        ->and(arNormalize(['status' => 'ملغي'])->status)->toBe(ReservationStatus::CANCELLED)
        ->and(arNormalize(['children_ages' => '٥، ٧'])->childrenAges)->toBe([5, 7]);
});

it('reads the Arabic decimal and thousands marks, or refuses', function (string $raw, ?float $value) {
    $row = arNormalize(['reservation_value' => $raw]);

    expect($row->reservationValue)->toBe($value)
        ->and(isset($row->errors['reservation_value']))->toBe($value === null);
})->with([['١٢٠٠٫٥٠', 1200.5], ['١٬٢٠٠٫٥٠', 1200.5], ['١٬٢٠٠', null]]);

it('writes problems and warnings in the uploader\'s language, whatever the request or the worker', function (string $language, string $screen) {
    Queue::fake();
    [$admin, $hotel] = imHotel();
    $admin->forceFill(['locale' => $language])->save();
    $this->withHeaders(['X-Locale' => $screen]);

    $id = imUpload($this, $admin->fresh(), imCsv(['reservation_id', 'guest_phone', 'guest_email', 'arrival', 'departure', 'status', 'room'], [
        ['A', '+201005550100', '', '2030-09-01', '2030-09-04', 'confirmed', '101'],
        ['B', '', 'b@example.com', '2030-09-01', '2030-09-04', 'confirmed', '101'],
        ['C', '+201005550300', '', 'soon', '2030-09-04', 'confirmed', ''],
        ['D', '+201005550400', '', '2030-09-01', '2030-09-04', 'maybe', ''],
        ['E', '+201005550500', '', '2030-09-01', '', '', ''],
        ['', '', '', '', '', '', ''],
        ['F', '+201005550600', '', '2030-09-04', '2030-09-01', '', ''],
    ]))->assertStatus(202)->json('body.id');

    // The worker is another process: its language is not the request's.
    app()->setLocale($screen);
    $import = imRun($id);
    $rows = imRows($import);
    $texts = [...$rows->pluck('reason')->filter()->all(), ...$rows->flatMap(fn ($row) => array_column($row->warnings, 'message'))->all()];

    expect($import->status)->toBe(ImportStatus::COMPLETED)
        ->and([$import->imported, $import->invalid, $import->skipped])->toBe([2, 4, 1])
        // Two warnings on row 3: no phone, and the room taken by row 2.
        ->and($texts)->toHaveCount(7)
        ->and(array_filter($texts, fn (string $text) => isArabic($text) !== ($language === 'ar')))->toBe([])
        ->and(app()->getLocale())->toBe($screen)
        // Codes stay codes.
        ->and($rows[4]->fields)->toBe(['arrival_date'])
        ->and($rows[2]->outcome)->toBe(ImportRowOutcome::IMPORTED);
})->with([['ar', 'en'], ['en', 'ar']]);

it('says why a file or a run failed in the uploader\'s language', function () {
    [$admin, $hotel] = arUploader();

    $missing = imImport($this, $admin, imCsv(['هاتف النزيل', 'تاريخ المغادرة'], [['+201005550100', '2030-09-04']]));
    expect($missing->status)->toBe(ImportStatus::FAILED)
        ->and($missing->failure_reason)->toContain('تاريخ الوصول')->not->toContain('arrival_date');

    foreach ([PrepareReservationImportJob::class, WriteReservationImportJob::class] as $job) {
        $import = ReservationImport::create(['hotel_id' => $hotel->id, 'uploaded_by' => $admin->id, 'file_name' => 'a.csv', 'status' => ImportStatus::RUNNING, 'stage' => 'import', 'date_order' => 'day_first']);
        (new $job($import->id))->failed(new RuntimeException('boom'));

        $reason = TenantContext::withoutScope(fn () => $import->fresh()->failure_reason);
        expect(isArabic($reason))->toBeTrue()->and($reason)->not->toMatch('/[A-Za-z]{3}/');
    }
});

it('uses the hotel\'s language when the uploader is gone', function () {
    [, $hotel] = imHotel();
    hotelSpeaks($hotel, 'ar');
    $import = ReservationImport::create(['hotel_id' => $hotel->id, 'file_name' => 'a.csv', 'status' => ImportStatus::RUNNING, 'date_order' => 'day_first']);

    expect($import->language())->toBe('ar');
});

it('writes a cancelled booking\'s reason in the hotel\'s language, for the whole team', function () {
    [$admin, $hotel] = arUploader();
    abActivity($hotel, ['name' => 'Kayak']);

    imImport($this, $admin, imCsv([...AR_HEADER, 'النشاط', 'تاريخ النشاط'], [
        ['RES-1', '+201005550100', 'Ann Lee', '2030-09-01', '2030-09-04', 'ملغى', 'Kayak', '2030-09-02'],
    ]));

    expect(Booking::withoutGlobalScope('hotel')->sole()->cancellation_reason)->toBe('Imported with a cancelled or no-show reservation.');
});

it('downloads the report in Arabic, right to left', function () {
    [$admin] = arUploader();
    $import = imImport($this, $admin, imCsv(AR_HEADER, [['RES-1', '+201005550100', 'Ann Lee', 'قريبا', '2030-09-04', '']]));

    $read = function (string $locale) use ($admin, $import) {
        $response = $this->withHeaders([...apiHeaders(), 'X-Locale' => $locale])->actingAs($admin, 'sanctum')
            ->get("/api/reservation/imports/{$import->id}/report")->assertOk();

        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
    };

    $arabic = $read('ar');
    expect($arabic->getRightToLeft())->toBeTrue()
        ->and(array_filter($arabic->rangeToArray('A1:F1')[0], fn (string $heading) => ! isArabic($heading)))->toBe([])
        ->and($arabic->getCell('C2')->getValue())->toBe('غير صالحة')
        ->and($arabic->getCell('D2')->getValue())->toBe('تاريخ الوصول')
        ->and(isArabic($arabic->getCell('E2')->getValue()))->toBeTrue();

    $english = $read('en');
    expect($english->getRightToLeft())->toBeFalse()
        ->and($english->rangeToArray('A1:F1')[0])->toBe(['row_number', 'external_reference', 'outcome', 'fields', 'reason', 'warning'])
        ->and($english->getCell('C2')->getValue())->toBe('invalid')
        ->and($english->getCell('D2')->getValue())->toBe('arrival_date');
});

it('names the fields and the mapping problems in the request\'s language, and suggests Arabic columns', function () {
    [$admin] = imHotel();
    $this->withHeaders(['X-Locale' => 'ar']);

    $preview = imPreview($this, $admin, imCsv([...AR_HEADER, ''], [['RES-1', '+201005550100', 'Ann Lee', '2030-09-01', '2030-09-04', 'مؤكد', 'x']]))
        ->assertCreated()->json();

    expect(isArabic($preview['message']))->toBeTrue()
        ->and(collect($preview['body']['fields'])->firstWhere('key', 'arrival_date')['label'])->toBe('تاريخ الوصول')
        ->and(array_column($preview['body']['columns'], 'suggested_field'))->toBe(['reservation_reference', 'guest_phone', 'guest_full_name', 'arrival_date', 'departure_date', 'status', null])
        ->and($preview['body']['columns'][6]['header'])->toBe('العمود G');

    $errors = imConfirm($this, $admin, $preview['body']['id'], ['header_row' => 1, 'columns' => ['3' => 'guest_phone', '4' => 'guest_phone', '40' => 'floor', '5' => 'guest_full_name', '2' => 'guest_first_name']])
        ->assertUnprocessable()->json('errors.columns');

    expect($errors)->toHaveCount(5)->and(array_filter($errors, fn (string $error) => ! isArabic($error)))->toBe([]);
});

it('finishes a stopped import with a readable reason on the rows left', function () {
    Queue::fake();
    [$admin] = arUploader();
    $id = imUpload($this, $admin, imCsv(AR_HEADER, [['RES-1', '+201005550100', 'Ann Lee', '2030-09-01', '2030-09-04', '']]))->json('body.id');
    app()->call([new PrepareReservationImportJob($id), 'handle']);
    (new WriteReservationImportJob($id))->failed(new RuntimeException('boom'));

    $import = TenantContext::withoutScope(fn () => ReservationImport::findOrFail($id));
    expect(isArabic(imRows($import)[2]->reason))->toBeTrue();
});
