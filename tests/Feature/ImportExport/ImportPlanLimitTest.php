<?php

use App\Enums\ImportRowOutcome;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

/*
| Spec 044, FR-014: an import cannot take the account past its plan's room
| limit. A reservation that needs a new room past it is rejected with the
| reason; reservations in existing rooms import as usual.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
});

it('rejects only the reservations that need a room past the limit', function () {
    [$owner, $account, [$hotel]] = blAccount([2]);
    Subscription::query()->where('hotel_group_id', $account->id)->update(['trial_room_limit' => 2]);
    $existing = Room::where('hotel_id', $hotel->id)->orderBy('room_number')->value('room_number');

    $import = imImport($this, $owner, imCsv(
        ['guest_phone', 'guest_first_name', 'guest_last_name', 'room_number', 'arrival_date', 'departure_date'],
        [
            ['555-0400', 'Kept', 'Guest', $existing, '2026-09-01', '2026-09-04'],
            ['555-0401', 'New', 'Room', '999', '2026-09-01', '2026-09-04'],
        ],
    ));

    $rows = $import->rows()->orderBy('row_number')->get();

    expect($rows[0]->outcome)->toBe(ImportRowOutcome::IMPORTED)
        ->and($rows[1]->outcome)->toBe(ImportRowOutcome::INVALID)
        ->and($rows[1]->reason)->toContain('999')->toContain('at most 2 rooms')
        ->and(Room::where('hotel_id', $hotel->id)->count())->toBe(2)
        ->and(Reservation::where('hotel_id', $hotel->id)->count())->toBe(1);
});
