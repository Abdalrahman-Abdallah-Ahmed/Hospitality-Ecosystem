<?php

use App\Enums\UserRole;
use App\Models\ActivityCategory;
use App\Models\Hotel;
use App\Models\HotelSetup;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\StaffRole;
use App\Models\Subscription;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033 FR-017: a hotel's setup never reaches another hotel.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * Everything a preset can write, counted for one hotel.
 *
 * @return array<string, int>
 */
function hsFootprint(Hotel $hotel): array
{
    $count = fn (string $model) => $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count();

    return [
        'room_types' => RoomType::withoutGlobalScope('hotel')->withTrashed()->where('hotel_id', $hotel->id)->count(),
        'rooms' => $count(Room::class),
        'teams' => $count(Team::class),
        'task_categories' => $count(TaskCategory::class),
        'staff_roles' => StaffRole::withoutGlobalScope('hotel')->withTrashed()->where('hotel_id', $hotel->id)->count(),
        'activity_categories' => $count(ActivityCategory::class),
        'setup_rows' => HotelSetup::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count(),
    ];
}

it('keeps one hotel setup out of another hotel', function () {
    [$ownerA, $hotelA] = hsOwner('Isolation Hotel A');
    [$ownerB, $hotelB] = hsOwner('Isolation Hotel B');
    $before = hsFootprint($hotelB);

    hsCall($ownerA, 'POST', '/api/hotel-setup', [
        'answers' => ['property_type' => 'resort'],
        'preset' => 'resort',
        'rooms' => [['key' => 'room_type.villa', 'count' => 3]],
        'numbering' => ['format' => 'automatic'],
    ], $hotelA)->assertCreated();

    expect(hsFootprint($hotelB))->toBe($before);

    hsCall($ownerB, 'GET', '/api/hotel-setup', [], $hotelB)
        ->assertOk()
        ->assertJsonPath('body.status', 'not_completed');

    $catalog = hsCall($ownerB, 'GET', '/api/hotel-setup/catalog', [], $hotelB)->assertOk()->json('body.presets');
    $resort = collect($catalog)->firstWhere('key', 'resort');
    $villa = collect($resort['room_types'])->firstWhere('key', 'room_type.villa');

    expect($villa['exists'])->toBeFalse();
});

it('keeps one hotel room preview from reading another hotel room numbers', function () {
    [$ownerA, $hotelA] = hsOwner('Preview Hotel A');
    [$ownerB, $hotelB] = hsOwner('Preview Hotel B');

    hsCall($ownerA, 'POST', '/api/hotel-setup', [
        'answers' => ['property_type' => 'hostel'],
        'preset' => 'hostel',
        'rooms' => [['key' => 'room_type.private_double', 'count' => 2]],
        'numbering' => ['format' => 'automatic'],
    ], $hotelA)->assertCreated();

    hsCall($ownerB, 'POST', '/api/hotel-setup/room-preview', [
        'preset' => 'hostel',
        'rooms' => [['key' => 'room_type.private_double', 'count' => 2]],
        'numbering' => ['format' => 'automatic'],
    ], $hotelB)
        ->assertOk()
        ->assertJsonPath('body.types.0.first', '101')
        ->assertJsonPath('body.skipped_numbers', []);
});

it('keeps one hotel reminder dismissal out of another hotel', function () {
    [$ownerA, $hotelA] = hsOwner('Dismiss Hotel A');
    [$ownerB, $hotelB] = hsOwner('Dismiss Hotel B');

    hsCall($ownerA, 'POST', '/api/hotel-setup/dismiss', [], $hotelA)->assertOk();

    hsCall($ownerB, 'GET', '/api/hotel-setup', [], $hotelB)
        ->assertOk()
        ->assertJsonPath('body.reminder_dismissed', false);
});

// User Story 4: a hotel added to an account is set up on its own

it('sets up a second hotel of the account on its own, leaving the first unchanged', function () {
    [$owner, $first] = hsOwner('First Property');

    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'], $first)
        ->assertCreated();
    $firstBefore = hsFootprint($first);

    Subscription::query()->where('hotel_group_id', $owner->hotel_group_id)->update(['trial_hotel_limit' => 2]);
    app('auth')->forgetGuards();
    $secondId = $this->withHeaders(apiHeaders())
        ->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum')
        ->postJson("/api/superadmin/accounts/{$owner->hotel_group_id}/hotels", ['name' => 'Second Property', 'slug' => 'second-property', 'city' => 'Giza'])
        ->assertCreated()
        ->json('body.id');
    $second = Hotel::findOrFail($secondId);

    hsCall($owner, 'GET', '/api/hotel-setup', [], $second)
        ->assertOk()
        ->assertJsonPath('body.status', 'not_completed');

    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'resort'], 'preset' => 'resort'], $second)
        ->assertCreated();

    expect(hsFootprint($first))->toBe($firstBefore);
    hsCall($owner, 'GET', '/api/hotel-setup', [], $first)->assertJsonPath('body.preset', 'hostel');
    hsCall($owner, 'GET', '/api/hotel-setup', [], $second)->assertJsonPath('body.preset', 'resort');
});

it('refuses the owner working in a hotel outside their account', function () {
    [$owner] = hsOwner('Own Account Hotel');
    [, $foreign] = hsOwner('Foreign Account Hotel');

    expect(hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'], $foreign)->status())
        ->toBeIn([403, 404]);

    hsCall($owner, 'GET', '/api/hotel-setup', [], $foreign)->assertStatus(403);
});

it('shows the setup of another account hotel while working in this one', function () {
    [$owner, $first] = hsOwner('Home Property');

    Subscription::query()->where('hotel_group_id', $owner->hotel_group_id)->update(['trial_hotel_limit' => 2]);
    app('auth')->forgetGuards();
    $secondId = $this->withHeaders(apiHeaders())
        ->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum')
        ->postJson("/api/superadmin/accounts/{$owner->hotel_group_id}/hotels", ['name' => 'Other Property', 'slug' => 'other-property', 'city' => 'Giza'])
        ->assertCreated()
        ->json('body.id');

    hsCall($owner, 'POST', '/api/hotel-setup', ['answers' => ['property_type' => 'resort'], 'preset' => 'resort'], Hotel::findOrFail($secondId))
        ->assertCreated();

    // Working in the first hotel, reading the second one's record.
    hsCall($owner, 'GET', "/api/hotel/{$secondId}", [], $first)
        ->assertOk()
        ->assertJsonPath('body.setup.status', 'completed')
        ->assertJsonPath('body.setup.preset', 'resort');
});
