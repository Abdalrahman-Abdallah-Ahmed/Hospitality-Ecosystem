<?php

use App\Jobs\PruneImportUploadsJob;
use App\Models\ImportUpload;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

it('shows an upload\'s columns with suggestions and saves no record', function () {
    $hotel = avHotel();
    $type = avType($hotel, 'Double');

    $body = iuUpload(adminOfHotel($hotel), 'rooms', imCsv(['Rm', 'Category', '', 'Remarks'], [['101', 'Double', 'x', 'sea'], ['102', '', '', '']]))
        ->assertCreated()->assertJsonPath('body.status', 'waiting')->assertJsonPath('body.result', null)->json('body');

    expect($body['screen'])
        ->sheet->toBe(0)->header_row->toBe(1)->data_rows->toBe(2)->date_order->toBeNull()->decimal_mark->toBeNull()
        ->and(array_column($body['screen']['columns'], 'suggested_field'))->toBe(['room_number', 'room_type', null, null])
        ->and($body['screen']['columns'][2])->toMatchArray(['header' => 'Column C', 'samples' => ['x']])
        ->and($body['screen']['fields'][1])->toBe(['key' => 'room_type', 'label' => 'Room type', 'required' => false, 'required_for_new' => true, 'options' => [['value' => $type->id, 'label' => 'Double']]])
        ->and(Room::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a file it cannot use and keeps nothing of it', function (string $kind, Closure $file, string $field) {
    iuUpload(adminOfHotel(avHotel()), $kind, $file())->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(ImportUpload::withoutGlobalScopes()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'an unknown kind' => ['guests', fn () => imCsv(['a'], [['1']]), 'kind'],
    'not a spreadsheet' => ['rooms', fn () => UploadedFile::fake()->image('a.png'), 'file'],
    'a broken workbook' => ['rooms', fn () => UploadedFile::fake()->createWithContent('a.xls', 'not a workbook'), 'file'],
    'too large' => ['rooms', fn () => UploadedFile::fake()->create('a.csv', 5121, 'text/csv'), 'file'],
    'nothing in it' => ['rooms', fn () => iuBook(['Rooms' => [['']]]), 'file'],
    'too many rows' => ['rooms', fn () => imCsv(['Rm'], array_map(fn (int $i) => [$i], range(1, 5011))), 'file'],
]);

it('reads an upload whose temporary file has no extension', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'phpimport'.uniqid();
    file_put_contents($path, "Rm\n101\n");

    iuUpload(adminOfHotel(avHotel()), 'rooms', new UploadedFile($path, 'rooms.csv', 'text/csv', null, true))->assertCreated();
});

it('lets the user pick the sheet and the header row without reading the file again', function () {
    $admin = adminOfHotel(avHotel());
    $upload = iuUpload($admin, 'rooms', iuBook([
        'Notes' => [['']],
        'Prices' => [['Type', 'Price'], ['Double', 90]],
        'List' => [['Grand Hotel'], ['Rooms 2026'], ['Rm', 'Flr'], ['101', '1']],
    ]))->assertCreated()->json('body');

    expect($upload['screen']['sheet'])->toBe(1)
        ->and(array_column($upload['screen']['sheets'], 'name'))->toBe(['Notes', 'Prices', 'List']);

    Storage::disk('local')->delete(Storage::disk('local')->allFiles());
    $screen = fdGet($this, $admin, "/api/imports/{$upload['id']}?sheet=2&header_row=3")->assertOk()->json('body.screen');

    expect(array_column($screen['columns'], 'header'))->toBe(['Rm', 'Flr'])->and($screen['data_rows'])->toBe(1);
    fdGet($this, $admin, "/api/imports/{$upload['id']}?sheet=3")->assertUnprocessable();
    fdGet($this, $admin, "/api/imports/{$upload['id']}?header_row=11")->assertUnprocessable();
});

it('lists the open uploads of one kind, newest first, without their screens', function () {
    $admin = adminOfHotel(avHotel());
    $upload = fn (string $kind) => iuUpload($admin, $kind, imCsv(['Rm'], [['101']]))->assertCreated()->json('body.id');
    [$first, , $third, $expired] = [$upload('rooms'), $upload('sales'), $upload('rooms'), $upload('rooms')];
    ImportUpload::whereKey($expired)->update(['expires_at' => now()->subMinute()]);

    $list = fdGet($this, $admin, '/api/imports?kind=rooms')->assertOk()->json('body.data');

    expect(array_column($list, 'id'))->toBe([$third, $first])->and($list[0])->not->toHaveKey('screen');
    fdGet($this, $admin, '/api/imports')->assertUnprocessable();
    fdGet($this, $admin, "/api/imports/{$expired}")->assertStatus(410);
});

it('discards an upload with its file', function () {
    $admin = adminOfHotel(avHotel());
    $id = iuUpload($admin, 'rooms', imCsv(['Rm'], [['101']]))->json('body.id');
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->deleteJson("/api/imports/{$id}")->assertOk();

    expect(ImportUpload::withoutGlobalScopes()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('prunes expired uploads and their files, but none being imported', function () {
    $admin = adminOfHotel(avHotel());
    $ids = array_map(fn () => iuUpload($admin, 'rooms', imCsv(['Rm'], [['101']]))->json('body.id'), range(1, 4));
    ImportUpload::withoutGlobalScopes()->whereKey(array_slice($ids, 0, 3))->update(['expires_at' => now()->subMinute()]);
    ImportUpload::withoutGlobalScopes()->whereKey($ids[1])->update(['status' => 'queued']);
    ImportUpload::withoutGlobalScopes()->whereKey($ids[2])->update(['status' => 'running']);

    (new PruneImportUploadsJob)->handle();

    expect(ImportUpload::withoutGlobalScopes()->orderBy('id')->pluck('id')->all())->toBe(array_slice($ids, 1))
        ->and(Storage::disk('local')->allFiles())->toHaveCount(3);
});
