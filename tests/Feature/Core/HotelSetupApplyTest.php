<?php

use App\Enums\HousekeepingStatusesEnum;
use App\Enums\Permission;
use App\Enums\PropertyPreset;
use App\Enums\RoomStatusesEnum;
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
use App\Support\Setup\PresetCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033: applying a preset (US1), with rooms (US1b), adjusted (US2), and
| skipped or dismissed (US3).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function hsApplyBody(string $preset = 'city_hotel', array $overrides = []): array
{
    return [
        'answers' => ['property_type' => 'hotel', 'size' => 'from_21_to_80', 'facilities' => []],
        'preset' => $preset,
        ...$overrides,
    ];
}

/**
 * The names of one kind of record in a hotel, sorted.
 *
 * @param  class-string  $model
 * @return list<string>
 */
function hsNames(string $model, Hotel $hotel): array
{
    return $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->orderBy('name')->pluck('name')->all();
}

// User Story 1: apply a preset

it('creates every item of the preset in the hotel, reusing the default teams', function () {
    [$owner, $hotel] = hsOwner();
    $preset = PresetCatalog::get(PropertyPreset::CITY_HOTEL);

    $response = hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody())
        ->assertCreated()
        ->assertJsonPath('body.setup.status', 'completed')
        ->assertJsonPath('body.setup.preset', 'city_hotel')
        ->assertJsonPath('body.created.room_types', 5)
        ->assertJsonPath('body.created.teams', 1)
        ->assertJsonPath('body.created.staff_roles', 4)
        ->assertJsonPath('body.created.activity_categories', 4)
        ->assertJsonPath('body.created.rooms', 0);

    $existing = collect($response->json('body.existing'))->pluck('key');
    expect($existing)->toContain('team.housekeeping', 'team.maintenance', 'task_category.housekeeping.cleaning',
        'task_category.housekeeping.inspection', 'task_category.maintenance.maintenance');

    expect(hsNames(RoomType::class, $hotel))->toBe(collect($preset['room_types'])->pluck('name')->sort()->values()->all())
        ->and(hsNames(Team::class, $hotel))->toBe(['Front Office', 'Housekeeping', 'Maintenance'])
        ->and(hsNames(StaffRole::class, $hotel))->toBe(['Front Desk', 'Housekeeper', 'Maintenance Technician', 'Supervisor'])
        ->and(hsNames(ActivityCategory::class, $hotel))->toBe(['Airport transfer', 'City tours', 'Dining', 'Meeting rooms']);

    // Seven categories in all: three defaults plus four from the preset.
    expect(TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(7);

    $laundry = TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Laundry')->sole();
    expect($laundry->team_id)->toBe($hotel->fresh()->housekeeping_team_id);

    $deluxe = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Deluxe')->sole();
    expect((float) $deluxe->base_price)->toBe(0.0)
        ->and($deluxe->is_active)->toBeTrue()
        ->and($deluxe->adult_capacity)->toBe(2)
        ->and($deluxe->max_occupancy)->toBe(2)
        ->and($deluxe->bed_configuration)->toBe(['beds' => [['type' => 'king', 'count' => 1]]]);

    $frontDesk = StaffRole::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Front Desk')->sole();
    $catalogRole = collect($preset['staff_roles'])->firstWhere('key', 'staff_role.front_desk');
    expect($frontDesk->permissions)->toBe(array_map(fn (Permission $p) => $p->value, $catalogRole['permissions']));

    $kinds = collect($response->json('body.next_steps'))->pluck('kind');
    expect($kinds)->toContain('set_prices', 'add_rooms');

    hsCall($owner, 'GET', '/api/hotel-setup')
        ->assertOk()
        ->assertJsonPath('body.status', 'completed')
        ->assertJsonPath('body.preset', 'city_hotel');
});

it('records one summary event with the answers and no per-record events', function () {
    [$owner, $hotel] = hsOwner();
    $before = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort', [
        'answers' => ['property_type' => 'hotel', 'size' => 'up_to_20', 'facilities' => ['spa', 'tours']],
    ]))->assertCreated();

    $events = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->get();
    expect($events)->toHaveCount($before + 1);

    $event = $events->firstWhere('event_type', 'hotel_setup.applied');
    expect($event)->not->toBeNull()
        ->and($event->actor_id)->toBe($owner->id)
        ->and($event->context)->toMatchArray([
            'preset' => 'resort',
            'property_type' => 'hotel',
            'size' => 'up_to_20',
            'facilities' => 'spa,tours',
            'created_room_types' => 5,
            'existing_teams' => 2,
        ]);
});

it('refuses a second apply and creates nothing more', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody())->assertCreated();
    $roomTypes = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort'))->assertStatus(409);

    expect(RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe($roomTypes);
});

it('cannot hold two setup rows for one hotel', function () {
    [, $hotel] = hsOwner();

    HotelSetup::create(['hotel_id' => $hotel->id, 'status' => 'not_completed']);

    expect(fn () => HotelSetup::create(['hotel_id' => $hotel->id, 'status' => 'not_completed']))
        ->toThrow(QueryException::class);
});

it('fills an emptied housekeeping setting but never overwrites a set one', function () {
    [$owner, $hotel] = hsOwner();
    $other = Team::withoutGlobalScope('hotel')->create(['hotel_id' => $hotel->id, 'name' => 'Engineering', 'is_active' => true]);
    $hotel->forceFill(['cleaning_task_category_id' => null, 'maintenance_team_id' => $other->id])->saveQuietly();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody())
        ->assertCreated()
        ->assertJsonPath('body.settings_filled', ['cleaning_task_category_id']);

    $hotel->refresh();
    $cleaning = TaskCategory::withoutGlobalScope('hotel')->find($hotel->cleaning_task_category_id);

    expect($cleaning->name)->toBe('Cleaning')
        ->and($cleaning->team_id)->toBe($hotel->housekeeping_team_id)
        ->and($hotel->maintenance_team_id)->toBe($other->id);
});

it('rejects an unknown preset or an item key from another preset', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('palace'))
        ->assertUnprocessable()->assertJsonValidationErrors('preset');

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('city_hotel', ['exclude' => ['room_type.villa']]))
        ->assertUnprocessable()->assertJsonValidationErrors('exclude.0');
});

// User Story 1b: rooms and prices

/**
 * @param  list<array<string, mixed>>  $rooms
 * @param  array<string, mixed>  $numbering
 * @return array<string, mixed>
 */
function hsRoomsBody(array $rooms, array $numbering = ['format' => 'automatic']): array
{
    return hsApplyBody('city_hotel', ['rooms' => $rooms, 'numbering' => $numbering]);
}

it('creates the rooms asked for, available and clean, under their types', function () {
    [$owner, $hotel] = hsOwner();

    $response = hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([
        ['key' => 'room_type.standard_double', 'count' => 3, 'price' => 120],
        ['key' => 'room_type.twin', 'count' => 2],
    ]))->assertCreated()
        ->assertJsonPath('body.created.rooms', 5)
        ->assertJsonPath('body.rooms.0.key', 'room_type.standard_double')
        ->assertJsonPath('body.rooms.0.numbers', ['101', '102', '103'])
        ->assertJsonPath('body.rooms.1.numbers', ['104', '105']);

    $rooms = Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->with('roomType')->orderBy('room_number')->get();

    expect($rooms)->toHaveCount(5)
        ->and($rooms->pluck('status')->unique()->all())->toBe([RoomStatusesEnum::AVAILABLE])
        ->and($rooms->pluck('housekeeping_status')->unique()->all())->toBe([HousekeepingStatusesEnum::CLEAN])
        ->and($rooms->take(3)->pluck('roomType.name')->unique()->all())->toBe(['Standard Double'])
        ->and($rooms->slice(3)->pluck('roomType.name')->unique()->values()->all())->toBe(['Twin']);

    $double = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Standard Double')->sole();
    expect((float) $double->base_price)->toBe(120.0);

    $steps = collect($response->json('body.next_steps'))->keyBy('kind');
    expect($steps)->not->toHaveKey('add_rooms')
        ->and($steps['set_prices']['room_types'])->not->toContain('Standard Double')
        ->and($steps['set_prices']['room_types'])->toContain('Twin');
});

it('prices a room type even when it gets no rooms', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.deluxe', 'count' => 0, 'price' => 250.5]]))
        ->assertCreated()
        ->assertJsonPath('body.created.rooms', 0);

    $deluxe = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Deluxe')->sole();
    expect((float) $deluxe->base_price)->toBe(250.5);
});

it('treats all counts at zero as adding rooms later', function () {
    [$owner] = hsOwner();

    $response = hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 0]], []))
        ->assertCreated()
        ->assertJsonPath('body.created.rooms', 0);

    expect(collect($response->json('body.next_steps'))->pluck('kind'))->toContain('add_rooms');
});

it('rejects rooms for a room type that was left out or is not in the preset', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('city_hotel', [
        'exclude' => ['room_type.twin'],
        'rooms' => [['key' => 'room_type.twin', 'count' => 1]],
        'numbering' => ['format' => 'automatic'],
    ]))->assertUnprocessable()->assertJsonValidationErrors('rooms.0.key');

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.villa', 'count' => 1]]))
        ->assertUnprocessable()->assertJsonValidationErrors('rooms.0.key');
});

it('rejects room counts over the limits and rooms with no numbering', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 501]]))
        ->assertUnprocessable()->assertJsonValidationErrors('rooms.0.count');

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([
        ['key' => 'room_type.twin', 'count' => 500],
        ['key' => 'room_type.deluxe', 'count' => 500],
        ['key' => 'room_type.standard_single', 'count' => 1],
    ]))->assertUnprocessable()->assertJsonValidationErrors('rooms');

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 1]], []))
        ->assertUnprocessable()->assertJsonValidationErrors('numbering.format');

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 1]], ['format' => 'by_floor', 'settings' => ['per_floor' => 0]]))
        ->assertUnprocessable()->assertJsonValidationErrors('numbering.settings.per_floor');
});

it('previews exactly the numbers the apply then uses', function () {
    [$owner] = hsOwner();
    $plan = [
        'rooms' => [['key' => 'room_type.standard_double', 'count' => 3], ['key' => 'room_type.twin', 'count' => 2]],
        'numbering' => ['format' => 'by_floor', 'settings' => ['first_floor' => 1, 'per_floor' => 2]],
    ];

    hsCall($owner, 'POST', '/api/hotel-setup/room-preview', ['preset' => 'city_hotel', ...$plan])
        ->assertOk()
        ->assertJsonPath('body.total', 5)
        ->assertJsonPath('body.types.0', ['key' => 'room_type.standard_double', 'count' => 3, 'first' => '101', 'last' => '201'])
        ->assertJsonPath('body.types.1', ['key' => 'room_type.twin', 'count' => 2, 'first' => '202', 'last' => '301']);

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('city_hotel', $plan))
        ->assertCreated()
        ->assertJsonPath('body.rooms.0.numbers', ['101', '102', '201'])
        ->assertJsonPath('body.rooms.1.numbers', ['202', '301']);
});

it('skips a number taken by a room added by hand before the setup', function () {
    [$owner, $hotel] = hsOwner();
    $type = RoomType::withoutGlobalScope('hotel')->create([
        'hotel_id' => $hotel->id, 'name' => 'Old Room', 'max_occupancy' => 2, 'adult_capacity' => 2, 'child_capacity' => 0, 'base_price' => 50,
    ]);
    Room::withoutGlobalScope('hotel')->create(['hotel_id' => $hotel->id, 'room_number' => '101', 'room_type_id' => $type->id, 'status' => 'available', 'housekeeping_status' => 'clean']);

    hsCall($owner, 'POST', '/api/hotel-setup/room-preview', ['preset' => 'city_hotel', 'rooms' => [['key' => 'room_type.twin', 'count' => 2]], 'numbering' => ['format' => 'automatic']])
        ->assertOk()
        ->assertJsonPath('body.skipped_numbers', ['101']);

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 2]]))
        ->assertCreated()
        ->assertJsonPath('body.rooms.0.numbers', ['102', '103']);
});

it('lets a reservation and a check-out cleaning task work straight after setup', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([['key' => 'room_type.twin', 'count' => 1]]))->assertCreated();

    $hotel->refresh();
    $type = RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('name', 'Twin')->sole();
    $room = Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->sole();

    $this->travelTo(now()->subDay()->startOfDay()->addHours(14));
    $reservation = fdBook($hotel, $type, [$room->id], [
        'arrival_date' => now()->toDateString(),
        'departure_date' => now()->addDay()->toDateString(),
    ]);
    [$stay] = fdStays($reservation);
    fdPost($this, $owner, "/api/stays/{$stay->id}/check-in")->assertOk();
    $this->travelBack();
    $this->travelTo(now()->startOfDay()->addHours(11));
    fdPost($this, $owner, "/api/stays/{$stay->id}/check-out")->assertOk();

    $task = Task::withoutGlobalScope('hotel')->where('room_id', $room->id)->sole();
    $cleaning = TaskCategory::withoutGlobalScope('hotel')->find($task->task_category_id);

    expect($cleaning->name)->toBe('Cleaning')
        ->and($task->assigned_to_team_id)->toBe($hotel->housekeeping_team_id);
});

it('creates the full 1,000 rooms in one apply, quickly', function () {
    [$owner, $hotel] = hsOwner();
    $started = microtime(true);

    hsCall($owner, 'POST', '/api/hotel-setup', hsRoomsBody([
        ['key' => 'room_type.twin', 'count' => 500],
        ['key' => 'room_type.deluxe', 'count' => 500],
    ]))->assertCreated()->assertJsonPath('body.created.rooms', 1000);

    expect(microtime(true) - $started)->toBeLessThan(5.0)
        ->and(Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->distinct()->count('room_number'))->toBe(1000);
});

// User Story 2: switch preset and leave items out

it('applies a preset other than the recommended one, without the items left out', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort', [
        'exclude' => ['activity_category.water_sports', 'staff_role.guest_experience'],
    ]))->assertCreated()->assertJsonPath('body.setup.preset', 'resort');

    expect(hsNames(ActivityCategory::class, $hotel))->not->toContain('Water sports')->toContain('Kids club')
        ->and(hsNames(StaffRole::class, $hotel))->not->toContain('Guest Experience')->toContain('Supervisor');
});

it('leaves out the task categories of a team that is left out', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('resort', ['exclude' => ['team.guest_experience']]))
        ->assertCreated();

    expect(hsNames(Team::class, $hotel))->not->toContain('Guest Experience')
        ->and(hsNames(TaskCategory::class, $hotel))->not->toContain('Activity setup')->not->toContain('Excursion');
});

it('ignores leaving out an item the hotel already has', function () {
    [$owner, $hotel] = hsOwner();

    $response = hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('city_hotel', ['exclude' => ['team.housekeeping']]))
        ->assertCreated();

    expect(hsNames(Team::class, $hotel))->toContain('Housekeeping')
        ->and(hsNames(TaskCategory::class, $hotel))->toContain('Laundry')
        ->and(collect($response->json('body.existing'))->pluck('key'))->toContain('team.housekeeping');
});

it('refuses an apply that would create nothing', function () {
    [$owner, $hotel] = hsOwner();
    $preset = PresetCatalog::get(PropertyPreset::HOSTEL);
    $everything = [
        ...array_column($preset['room_types'], 'key'),
        ...array_column($preset['staff_roles'], 'key'),
        ...array_column($preset['activity_categories'], 'key'),
        'team.front_desk',
        'task_category.housekeeping.bed_change',
    ];

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody('hostel', [
        'answers' => ['property_type' => 'hostel'],
        'exclude' => $everything,
    ]))->assertUnprocessable()->assertJsonValidationErrors('exclude');

    hsCall($owner, 'GET', '/api/hotel-setup')->assertJsonPath('body.status', 'not_completed');
});

// User Story 3: skip and dismiss

it('reports a skipped hotel as not set up, with the reminder on', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'GET', '/api/hotel-setup')
        ->assertOk()
        ->assertJsonPath('body.status', 'not_completed')
        ->assertJsonPath('body.reminder_dismissed', false);
});

it('dismisses the reminder once, and still lets the owner apply', function () {
    [$owner, $hotel] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/dismiss')
        ->assertOk()
        ->assertJsonPath('body.reminder_dismissed', true)
        ->assertJsonPath('body.status', 'not_completed');
    hsCall($owner, 'POST', '/api/hotel-setup/dismiss')->assertOk()->assertJsonPath('body.reminder_dismissed', true);

    expect(EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('event_type', 'hotel_setup.reminder_dismissed')->count())->toBe(1);

    hsCall($owner, 'GET', '/api/user')->assertOk()->assertJsonPath('body.hotel.setup.reminder_dismissed', true);

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody())
        ->assertCreated()
        ->assertJsonPath('body.setup.status', 'completed')
        ->assertJsonPath('body.setup.reminder_dismissed', true);
});

it('refuses to dismiss the reminder once the hotel is set up', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup', hsApplyBody())->assertCreated();

    hsCall($owner, 'POST', '/api/hotel-setup/dismiss')->assertStatus(409);
});
