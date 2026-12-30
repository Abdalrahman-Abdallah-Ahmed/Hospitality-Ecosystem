<?php

use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\UsageCounter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

function riRooms(Hotel $hotel): array
{
    return Room::withoutGlobalScopes()->where('hotel_id', $hotel->id)->orderBy('room_number')->get()->keyBy('room_number')->all();
}

function riImport(Hotel $hotel, array $header, array $rows, array $changes = [], string $action = 'import')
{
    return iuRun(adminOfHotel($hotel), 'rooms', imCsv($header, $rows), $changes, $action);
}

function riEvents(string $type): int
{
    return EventLog::withoutGlobalScopes()->where('event_type', $type)->count();
}

it('adds the rooms of a hotel\'s own spreadsheet', function () {
    Notification::fake();
    $hotel = avHotel();
    $type = avType($hotel, 'Double');
    $rows = array_map(fn (int $i) => [100 + $i, ' double ', intdiv($i, 20), 'x'], range(1, 120));

    $check = riImport($hotel, ['Rm', 'Category', 'Flr', 'Remarks'], $rows, action: 'check')->assertOk();
    expect($check->json('body.result'))->toMatchArray(['checked_only' => true, 'added' => 120, 'ignored_columns' => ['Remarks'], 'errors' => []])
        ->and(riRooms($hotel))->toBe([])
        ->and(riEvents('hotel.rooms_imported'))->toBe(0);

    riImport($hotel, ['Rm', 'Category', 'Flr', 'Remarks'], $rows)->assertAccepted()
        ->assertJsonPath('body.status', 'imported')->assertJsonPath('body.screen', null)
        ->assertJsonPath('body.result.checked_only', false)->assertJsonPath('body.result.added', 120);

    $rooms = riRooms($hotel);
    expect($rooms)->toHaveCount(120)
        ->and($rooms[101])->room_type_id->toBe($type->id)->floor->toBe('0')->status->value->toBe('available')->housekeeping_status->value->toBe('clean')
        ->and(riEvents('room.created'))->toBe(120)
        ->and(EventLog::withoutGlobalScopes()->where('event_type', 'hotel.rooms_imported')->sole())
        ->actor_id->toBe(adminOfHotel($hotel)->id)->hotel_id->toBe($hotel->id)->changes->toEqual(['added' => 120, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0])
        ->and((int) UsageCounter::withoutGlobalScopes()->where('feature_code', 'rooms')->value('used'))->toBe(120);
    Notification::assertNothingSent();
});

it('asks once about a room type it does not know, and never adds one', function () {
    $hotel = avHotel();
    $double = avType($hotel, 'Double Room');
    avType($hotel, 'Suite');
    $foreign = avType(avHotel(), 'Theirs');
    $rows = [...array_map(fn (int $i) => [$i, $i % 2 ? 'DBL' : 'dbl '], range(1, 40)), [41, 'Suite']];
    $dbl = fn (?string $value) => ['names' => [['field' => 'room_type', 'name' => 'DBL', 'value' => $value], ['field' => 'room_type', 'name' => 'Suite', 'value' => $double->id]]];

    $unknown = riImport($hotel, ['room', 'type'], $rows);
    expect(iuErrors($unknown))->toHaveCount(40)
        ->and($unknown->json('body.result.unknown_names'))->toEqual([['field' => 'room_type', 'name' => 'DBL', 'rows' => 40]])
        ->and($unknown->json('body.result.added'))->toBe(1)
        ->and(riRooms($hotel))->toBe([]);

    riImport($hotel, ['room', 'type'], $rows, $dbl($foreign->id))->assertUnprocessable()->assertJsonValidationErrors('names.0.value');
    riImport($hotel, ['room', 'type'], $rows, $dbl($double->id))->assertJsonPath('body.result.added', 41)
        ->assertJsonPath('body.result.matched_names.0.label', 'Double Room');

    expect(riRooms($hotel)[1]->room_type_id)->toBe($double->id)
        // The hotel's own name always means itself, whatever is sent.
        ->and(riRooms($hotel)[41]->roomType->name)->toBe('Suite')
        ->and($hotel->roomTypes()->count())->toBe(2);
});

it('takes one room type for the whole file, or a column, not both', function () {
    $hotel = avHotel();
    $type = avType($hotel, 'Double');

    riImport($hotel, ['room'], [['1'], ['2']], ['defaults' => ['room_type' => $type->id]])->assertJsonPath('body.result.added', 2);
    riImport($hotel, ['room', 'type'], [['3', 'Double']], ['defaults' => ['room_type' => $type->id]])->assertUnprocessable();
    riImport($hotel, ['room'], [['3']], ['defaults' => ['room_type' => avType(avHotel(), 'Theirs')->id]])->assertUnprocessable();
    riImport($hotel, ['room'], [['3']], ['defaults' => ['floor' => '1']])->assertUnprocessable();

    expect(riRooms($hotel))->toHaveCount(2);
});

it('names every problem with the match at once', function () {
    $hotel = avHotel();

    $errors = riImport($hotel, ['a', 'b', 'c'], [['1', '2', '3']], ['columns' => ['0' => 'floor', '1' => 'floor', '2' => 'colour', '9' => 'building']])
        ->assertUnprocessable()->json('errors.columns');

    expect($errors)->toHaveCount(4);
});

it('lists every wrong row by its number in the file and saves nothing', function () {
    $hotel = avHotel();
    avType($hotel, 'Double');

    $response = iuRun(adminOfHotel($hotel), 'rooms', iuBook(['Rooms' => [
        ['Grand Hotel'], ['Room list'], ['Room', 'Type', 'Building'],
        ['101', 'Double', 'A'], ['', 'Double', 'A'], ['', '', ''], ['103', '', 'A'], [' 104', 'Double', str_repeat('b', 101)], ['a1', 'Double', ''], ['A1 ', 'Double', ''],
    ]]), ['header_row' => 3, 'columns' => ['room_number', 'room_type', 'building']]);

    expect(iuErrors($response))->toBe(['5 room_number', '7 room_type', '8 building', '9 room_number', '10 room_number'])
        ->and($response->json('body.result.added'))->toBe(1)
        ->and(riRooms($hotel))->toBe([]);
});

it('keeps a room number as written', function () {
    $hotel = avHotel();
    avType($hotel, 'Double');

    iuRun(adminOfHotel($hotel), 'rooms', iuBook(['Rooms' => [['Room', 'Type'], ['012', 'Double'], [12, 'Double'], [13.0, 'Double'], ['١٤', 'Double']]]))
        ->assertJsonPath('body.status', 'imported');

    expect(array_map(strval(...), array_keys(riRooms($hotel))))->toBe(['012', '12', '13', '14']);
});

it('keeps to the plan\'s room limit, counting only new rooms', function () {
    [$owner, $account] = blAccount([1]);
    $hotel = $owner->hotel;
    avType($hotel, 'Double');
    $number = Room::withoutGlobalScopes()->where('hotel_id', $hotel->id)->value('room_number');
    $account->subscription->forceFill(['trial_room_limit' => 3])->save();
    $max = $account->subscription->fresh()->maxRoomsPerHotel();
    $rows = fn (int $new) => [[$number, 'Double', '9'], ...array_map(fn (int $i) => ["N{$i}", 'Double', '1'], $new ? range(1, $new) : [])];

    foreach (['check', 'import'] as $action) {
        $over = iuRun($owner, 'rooms', imCsv(['room', 'type', 'floor'], $rows($max)), action: $action);
        expect(iuErrors($over))->toBe([''])
            ->and($over->json('body.result.errors.0.limit'))->toMatchArray(['limit' => 'rooms', 'max' => $max, 'current' => 1]);
    }

    iuRun($owner, 'rooms', imCsv(['room', 'type', 'floor'], $rows($max - 1)))->assertJsonPath('body.result.added', $max - 1);
    // Full now: changing rooms is still allowed.
    iuRun($owner, 'rooms', imCsv(['room', 'floor'], [[$number, '7']]))->assertJsonPath('body.result.updated', 1);
});

it('changes only what the file says about an existing room', function () {
    $hotel = avHotel();
    $type = avType($hotel, 'Double');
    [$a, $b] = avRooms($hotel, $type, 2);
    $a->forceFill(['room_number' => 'A1', 'floor' => '1', 'building' => 'Main', 'status' => 'occupied', 'housekeeping_status' => 'dirty'])->saveQuietly();
    $b->forceFill(['room_number' => 'B1', 'floor' => '2', 'status' => 'out_of_order'])->saveQuietly();
    $file = [['a1', '5', ''], ['B1', '2', '']];

    riImport($hotel, ['room', 'floor', 'building'], $file, action: 'check')->assertJsonPath('body.result.updated', 1)->assertJsonPath('body.result.unchanged', 1);
    riImport($hotel, ['room', 'floor', 'building'], $file)->assertJsonPath('body.result.updated', 1);

    expect($a->fresh())->room_number->toBe('A1')->floor->toBe('5')->building->toBe('Main')->status->value->toBe('occupied')->housekeeping_status->value->toBe('dirty')
        ->and($b->fresh()->status->value)->toBe('out_of_order')
        ->and(riEvents('room.updated'))->toBe(1);

    riImport($hotel, ['room', 'floor', 'building'], $file)->assertJsonPath('body.result.updated', 0)->assertJsonPath('body.result.unchanged', 2);
    expect(riEvents('room.updated'))->toBe(1);
});

it('counts new and changed rooms the same in a check and an import', function () {
    $hotel = avHotel();
    $type = avType($hotel, 'Double');
    avRooms($hotel, $type, 1)[0]->forceFill(['room_number' => '1'])->saveQuietly();
    $counts = fn (string $action) => array_intersect_key(riImport($hotel, ['room', 'type', 'floor'], [['1', '', '3'], ['2', 'Double', '3']], action: $action)->json('body.result'), array_flip(['added', 'updated', 'unchanged']));

    expect($counts('check'))->toBe(['added' => 1, 'updated' => 1, 'unchanged' => 0])->and($counts('import'))->toBe(['added' => 1, 'updated' => 1, 'unchanged' => 0]);
});

it('reads Arabic headings and digits, and answers in the request\'s language', function () {
    $hotel = avHotel();
    avType($hotel, 'مزدوجة');
    $this->withHeaders(['X-Locale' => 'ar']);

    riImport($hotel, ['رقم الغرفة', 'نوع الغرفة', 'الطابق'], [['١٠١', 'مزدوجة', '٣']])->assertJsonPath('body.result.added', 1);
    $errors = riImport($hotel, ['رقم الغرفة', 'نوع الغرفة'], [['102', 'x'], ['', 'مزدوجة'], ['103', '']], action: 'check')->json('body.result.errors');

    expect(riRooms($hotel)[101]->floor)->toBe('3')
        ->and(array_filter(array_column($errors, 'message'), fn (string $message) => ! isArabic($message)))->toBe([]);
});
