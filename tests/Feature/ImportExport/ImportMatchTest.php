<?php

use App\Models\ImportMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

/** heading => suggested field */
function mtSuggested(array $screen): array
{
    return array_column($screen['columns'], 'suggested_field', 'header');
}

it('suggests a file of the same kind as it was last matched', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    avType($hotel, 'Double');
    $changes = ['header_row' => 2, 'columns' => ['room_number', null, 'room_type', 'building'], 'date_order' => 'month_first', 'decimal_mark' => 'comma'];
    iuRun($admin, 'rooms', imCsv(['List', '', '', ''], [['Zimmer', 'Floor', 'Art', 'Haus'], ['1', '2', 'Double', 'B']]), $changes, 'check')->assertOk()->assertJsonPath('body.result.added', 1);

    $screen = iuUpload($admin, 'rooms', imCsv(['List', '', '', '', ''], [['Haus', 'Art', 'Floor', 'Zimmer', 'Wing'], ['1', '2', '3', '4', '5']]))->json('body.screen');

    // "Floor" was left unmatched on purpose; "Wing" is a known heading, but its field is taken.
    expect($screen)->header_row->toBe(2)->date_order->toBe('month_first')->decimal_mark->toBe('comma')
        ->and(mtSuggested($screen))->toBe(['Haus' => 'building', 'Art' => 'room_type', 'Floor' => null, 'Zimmer' => 'room_number', 'Wing' => null]);

    // Another kind, and another hotel, know nothing of it.
    foreach ([[$admin, 'sales'], [adminOfHotel(avHotel()), 'rooms']] as [$user, $kind]) {
        $other = iuUpload($user, $kind, imCsv(['Zimmer', 'Haus'], [['1', '2']]))->json('body.screen');
        expect($other['header_row'])->toBe(1)->and(mtSuggested($other))->toBe(['Zimmer' => null, 'Haus' => null]);
    }
});

it('keeps names from earlier files, lets one be cleared, and ignores a deleted type', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    [$double, $suite] = [avType($hotel, 'Double Room'), avType($hotel, 'Suite')];
    $name = fn (string $name, ?string $value) => ['names' => [['field' => 'room_type', 'name' => $name, 'value' => $value]]];
    $check = fn (string $type, array $changes = []) => iuRun($admin, 'rooms', imCsv(['room', 'type'], [['1', $type]]), $changes, 'check')->assertOk();

    $check('DBL', $name('DBL', $double->id))->assertJsonPath('body.result.matched_names.0.remembered', false);
    $check('STE', $name('STE', $suite->id));
    $check('dbl')->assertJsonPath('body.result.matched_names.0', ['field' => 'room_type', 'name' => 'dbl', 'value' => $double->id, 'label' => 'Double Room', 'remembered' => true]);

    $check('DBL', $name('DBL', null))->assertJsonPath('body.result.unknown_names.0.name', 'DBL');
    $check('DBL')->assertJsonPath('body.result.unknown_names.0.name', 'DBL');

    $suite->delete();
    $check('STE')->assertJsonPath('body.result.unknown_names.0.name', 'STE');
});

it('remembers nothing of a refused match, and reopens an upload as it was left', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $upload = iuUpload($admin, 'rooms', imCsv(['Zimmer', 'Zimmer'], [['1', '2']]))->json('body');
    $uri = "/api/imports/{$upload['id']}";

    fdPost($this, $admin, "{$uri}/check", iuOptions($upload['screen'], ['columns' => ['floor', 'floor']]))->assertUnprocessable();
    expect(ImportMatch::withoutGlobalScopes()->count())->toBe(0);

    fdPost($this, $admin, "{$uri}/check", iuOptions($upload['screen'], ['columns' => ['floor', 'room_number']]))->assertOk();
    // Two columns with one heading are told apart by position.
    expect(array_column(fdGet($this, $admin, $uri)->json('body.screen.columns'), 'suggested_field'))->toBe(['floor', 'room_number']);
});
