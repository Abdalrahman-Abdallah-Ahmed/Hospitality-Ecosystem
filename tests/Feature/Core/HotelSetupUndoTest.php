<?php

use App\Enums\UserRole;
use App\Models\ActivityCategory;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\HotelSetup;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\StaffRole;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033 User Story 5: undo removes exactly what the preset created, while
| nothing depends on it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * An owner whose hotel has the resort preset applied, with three villas.
 *
 * @return array{0: User, 1: Hotel}
 */
function huApplied(): array
{
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', [
        'answers' => ['property_type' => 'resort'],
        'preset' => 'resort',
        'rooms' => [['key' => 'room_type.villa', 'count' => 3]],
        'numbering' => ['format' => 'automatic'],
    ])->assertCreated();

    return [$owner, $hotel->fresh()];
}

function huRecord(string $model, Hotel $hotel, string $name)
{
    $query = $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', $name);

    return $query->sole();
}

it('removes what the preset created and keeps the defaults', function () {
    [$owner, $hotel] = hsOwner();
    $defaults = [
        'teams' => Team::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('id')->sort()->values()->all(),
        'categories' => TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('id')->sort()->values()->all(),
        'settings' => $hotel->only(['housekeeping_team_id', 'cleaning_task_category_id', 'inspection_task_category_id', 'maintenance_team_id', 'maintenance_task_category_id']),
    ];

    hsCall($owner, 'POST', '/api/hotel-setup', [
        'answers' => ['property_type' => 'resort'],
        'preset' => 'resort',
        'rooms' => [['key' => 'room_type.villa', 'count' => 3]],
        'numbering' => ['format' => 'automatic'],
    ])->assertCreated();

    hsCall($owner, 'DELETE', '/api/hotel-setup')
        ->assertOk()
        ->assertJsonPath('body.setup.status', 'not_completed')
        ->assertJsonPath('body.removed.rooms', 3)
        ->assertJsonPath('body.removed.room_types', 5)
        ->assertJsonPath('body.removed.teams', 2)
        ->assertJsonPath('body.removed.staff_roles', 5)
        ->assertJsonPath('body.removed.activity_categories', 6);

    $hotel->refresh();

    expect(RoomType::withoutGlobalScope('hotel')->withTrashed()->where('hotel_id', $hotel->id)->count())->toBe(0)
        ->and(StaffRole::withoutGlobalScope('hotel')->withTrashed()->where('hotel_id', $hotel->id)->count())->toBe(0)
        ->and(Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(0)
        ->and(ActivityCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(0)
        ->and(Team::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('id')->sort()->values()->all())->toBe($defaults['teams'])
        ->and(TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('id')->sort()->values()->all())->toBe($defaults['categories'])
        ->and($hotel->only(array_keys($defaults['settings'])))->toBe($defaults['settings']);

    hsCall($owner, 'GET', '/api/hotel-setup')
        ->assertJsonPath('body.status', 'not_completed')
        ->assertJsonPath('body.preset', null);
});

it('still removes a preset record after it was renamed', function () {
    [$owner, $hotel] = huApplied();
    $villa = huRecord(RoomType::class, $hotel, 'Villa');
    $villa->update(['name' => 'Beach Villa']);

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk();

    expect(RoomType::withoutGlobalScope('hotel')->withTrashed()->find($villa->id))->toBeNull();
});

it('empties a setting the apply filled', function () {
    [$owner, $hotel] = hsOwner();
    $hotel->forceFill(['cleaning_task_category_id' => null])->saveQuietly();

    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'])
        ->assertCreated()
        ->assertJsonPath('body.settings_filled', ['cleaning_task_category_id']);

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk();

    expect($hotel->fresh()->cleaning_task_category_id)->toBeNull();
});

it('lets the owner apply again after an undo, numbering from 101 again', function () {
    [$owner] = huApplied();

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk();

    hsCall($owner, 'POST', '/api/hotel-setup', [
        'answers' => ['property_type' => 'bnb'],
        'preset' => 'small_hotel',
        'rooms' => [['key' => 'room_type.double', 'count' => 2]],
        'numbering' => ['format' => 'automatic'],
    ])->assertCreated()->assertJsonPath('body.rooms.0.numbers', ['101', '102']);
});

it('keeps a dismissed reminder dismissed through an undo', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/dismiss')->assertOk();
    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'])->assertCreated();
    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk()->assertJsonPath('body.setup.reminder_dismissed', true);
});

it('refuses an undo blocked by a record that depends on the setup', function (string $kind, Closure $block) {
    [$owner, $hotel] = huApplied();
    $block($hotel);

    $response = hsCall($owner, 'DELETE', '/api/hotel-setup')->assertStatus(409);
    expect(collect($response->json('body.blockers'))->pluck('kind'))->toContain($kind);

    hsCall($owner, 'GET', '/api/hotel-setup')
        ->assertJsonPath('body.status', 'completed')
        ->assertJsonPath('body.undo.available', false);

    expect(collect(hsCall($owner, 'GET', '/api/hotel-setup')->json('body.undo.blockers'))->pluck('kind'))->toContain($kind);
    expect(RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Villa')->exists())->toBeTrue();
})->with([
    'a reservation' => ['reservations', function (Hotel $hotel) {
        $villa = huRecord(RoomType::class, $hotel, 'Villa');
        fdBook($hotel, $villa, [null]);
    }],
    'a deleted reservation' => ['reservations', function (Hotel $hotel) {
        $villa = huRecord(RoomType::class, $hotel, 'Villa');
        fdBook($hotel, $villa, [null])->delete();
    }],
    'a task' => ['tasks', fn (Hotel $hotel) => Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix the AC'])],
    'a booking' => ['bookings', fn (Hotel $hotel) => abBook($hotel, abActivity($hotel), now()->addDay()->toDateString())],
    'an employee with a preset role' => ['staff_role_holders', fn (Hotel $hotel) => User::factory()->role(UserRole::EMPLOYEE)->create([
        'hotel_id' => $hotel->id, 'staff_role_id' => huRecord(StaffRole::class, $hotel, 'Front Desk')->id,
    ])],
    'a member of a preset team' => ['team_members', fn (Hotel $hotel) => User::factory()->role(UserRole::EMPLOYEE)->create([
        'hotel_id' => $hotel->id, 'team_id' => huRecord(Team::class, $hotel, 'Front Office')->id,
    ])],
    'an activity in a preset category' => ['activities', fn (Hotel $hotel) => abActivity($hotel, [
        'category_id' => huRecord(ActivityCategory::class, $hotel, 'Kids club')->id,
    ])],
    'a room added by hand under a preset type' => ['rooms_added_by_hand', fn (Hotel $hotel) => Room::withoutGlobalScope('hotel')->create([
        'hotel_id' => $hotel->id, 'room_number' => 'V-9', 'room_type_id' => huRecord(RoomType::class, $hotel, 'Villa')->id,
        'status' => 'available', 'housekeeping_status' => 'clean',
    ])],
    'a category added by hand under a preset team' => ['task_categories_added_by_hand', fn (Hotel $hotel) => TaskCategory::withoutGlobalScope('hotel')->create([
        'hotel_id' => $hotel->id, 'team_id' => huRecord(Team::class, $hotel, 'Front Office')->id, 'name' => 'Lost property',
    ])],
]);

it('refuses an undo of a hotel that was not set up', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertStatus(409);
});

it('records one undo event with the removed counts', function () {
    [$owner, $hotel] = huApplied();

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk();

    $event = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('event_type', 'hotel_setup.undone')->sole();

    expect($event->actor_id)->toBe($owner->id)
        ->and($event->context)->toMatchArray(['preset' => 'resort', 'removed_rooms' => 3, 'removed_room_types' => 5]);
});

it('keeps one hotel undo out of another hotel', function () {
    [$ownerA, $hotelA] = huApplied();
    [$ownerB, $hotelB] = hsOwner('Undo Hotel B');
    hsCall($ownerB, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'resort'], 'preset' => 'resort'], $hotelB)->assertCreated();
    $bTypes = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotelB->id)->count();

    hsCall($ownerA, 'DELETE', '/api/hotel-setup', [], $hotelA)->assertOk();

    expect(RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotelB->id)->count())->toBe($bTypes)
        ->and(HotelSetup::withoutGlobalScope('hotel')->where('hotel_id', $hotelB->id)->sole()->isCompleted())->toBeTrue();
});

it('keeps a setting the owner changed after the apply', function () {
    [$owner, $hotel] = hsOwner();
    $hotel->forceFill(['housekeeping_team_id' => null])->saveQuietly();

    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'])
        ->assertCreated()
        ->assertJsonPath('body.settings_filled', ['housekeeping_team_id']);

    $own = Team::withoutGlobalScope('hotel')->create(['hotel_id' => $hotel->id, 'name' => 'Night HK', 'is_active' => true]);
    $hotel->forceFill(['housekeeping_team_id' => $own->id])->saveQuietly();

    hsCall($owner, 'DELETE', '/api/hotel-setup')->assertOk();

    expect($hotel->fresh()->housekeeping_team_id)->toBe($own->id);
});
