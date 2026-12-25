<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ActivityCategory;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\HotelPolicy;
use App\Models\StaffRole;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Spec 050, story 4: staff changes that were not recorded before, one entry
 * each, and never a password.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * The entries about one record, oldest first.
 */
function scrEntries(string $subjectId): array
{
    return EventLog::withoutGlobalScope('hotel')->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')->get()->all();
}

it('records the creation, change and deletion of a hotel\'s configuration', function (Closure $make, string $type, string $field, string $name) {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $this->actingAs($admin);

    $record = $make($hotel);
    $record->update([$field => 'Changed']);
    $record->update([$field => 'Changed']);
    $record->delete();

    $entries = scrEntries($record->id);

    expect(array_column(array_map(fn (EventLog $e) => ['type' => $e->event_type], $entries), 'type'))
        ->toBe(["{$type}.created", "{$type}.updated", "{$type}.deleted"])
        ->and($entries[1]->changes[$field]['to'])->toBe('Changed')
        ->and($entries[2]->subject_name)->toBe($name)
        ->and($entries[1]->actor_id)->toBe($admin->id);
})->with([
    'team' => [fn (Hotel $h) => Team::create(['hotel_id' => $h->id, 'name' => 'Night']), 'team', 'name', 'Changed'],
    'task category' => [fn (Hotel $h) => TaskCategory::create(['hotel_id' => $h->id, 'name' => 'Linen']), 'task_category', 'name', 'Changed'],
    'activity category' => [fn (Hotel $h) => ActivityCategory::create(['hotel_id' => $h->id, 'name' => 'Tours', 'slug' => 'tours']), 'activity_category', 'name', 'Changed'],
    'hotel policy' => [fn (Hotel $h) => HotelPolicy::create(['hotel_id' => $h->id, 'title' => 'Pets', 'content' => 'None', 'category' => 'hospitality_best_practices']), 'hotel_policy', 'title', 'Changed'],
]);

it('records a change to the hotel record', function () {
    $hotel = cmaHotel();
    $this->actingAs(cmaAdmin($hotel));

    $hotel->update(['name' => 'New Name']);
    $hotel->update(['name' => 'New Name']);

    expect(EventLog::withoutGlobalScope('hotel')->where('event_type', 'hotel.updated')->sole()->changes['name']['to'])->toBe('New Name');
});

it('records a user created, changed and deleted, with one entry for a role given at creation', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $role = StaffRole::create(['hotel_id' => $hotel->id, 'name' => 'Desk', 'permissions' => [Permission::ROOMS_VIEW->value]]);
    $this->actingAs($admin);

    $user = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'staff_role_id' => $role->id, 'name' => 'Omar']);
    $user->update(['staff_role_id' => null]);
    $user->update(['name' => 'Omar Ali']);
    $user->delete();

    $entries = scrEntries($user->id);

    expect(array_map(fn (EventLog $e) => $e->event_type, $entries))->toBe(['user.created', 'user.staff_role_assigned', 'user.updated', 'user.deleted'])
        ->and($entries[0]->changes['staff_role_id'])->toBe(['to' => $role->id])
        ->and($entries[1]->changes['staff_role_id']['from'])->toBe($role->id)
        ->and($entries[3]->subject_name)->toBe('Omar Ali');
});

it('names a changed password and never stores it or its hash', function () {
    $hotel = cmaHotel();
    $user = cmaAdmin($hotel);
    $this->actingAs($user);

    $user->update(['password' => 'Brand-new-Secret1!']);

    $entry = EventLog::withoutGlobalScope('hotel')->where('event_type', 'user.password_changed')->sole();
    $stored = json_encode(EventLog::withoutGlobalScope('hotel')->get()->map->getAttributes());

    expect($entry->context['changed_fields'])->toBe(['password'])
        ->and($entry->changes)->toBeNull()
        ->and($stored)->not->toContain('Brand-new-Secret1!')
        ->and($stored)->not->toContain('$2y$');
});

it('records one entry when a user changes their own password', function () {
    $hotel = cmaHotel();
    $user = cmaAdmin($hotel);
    $user->forceFill(['password' => 'Old-password-1!'])->save();
    EventLog::withoutGlobalScope('hotel')->getQuery()->delete();

    cmaRequest($this, $user, 'PUT', '/api/user/password', [
        'current_password' => 'Old-password-1!', 'password' => 'New-password-1!', 'password_confirmation' => 'New-password-1!',
    ])->assertOk();

    expect(EventLog::withoutGlobalScope('hotel')->pluck('event_type')->all())->toBe(['user.password_changed']);
});

it('records a hotel policy\'s content by name only', function () {
    $hotel = cmaHotel();
    $this->actingAs(cmaAdmin($hotel));
    $policy = HotelPolicy::create(['hotel_id' => $hotel->id, 'title' => 'Pets', 'content' => 'Old text', 'category' => 'hospitality_best_practices']);

    $policy->update(['content' => 'Secret new text']);

    $entry = EventLog::withoutGlobalScope('hotel')->where('event_type', 'hotel_policy.updated')->sole();

    expect($entry->context['changed_fields'])->toBe(['content'])
        ->and(json_encode($entry->getAttributes()))->not->toContain('Secret new text');
});

it('records one entry for a change of hotel settings', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);

    cmaRequest($this, $admin, 'PATCH', '/api/settings/hotel/general', ['values' => ['timezone' => 'Europe/Paris']])->assertOk();

    // `hotel.created` is the fixture's own.
    expect(EventLog::withoutGlobalScope('hotel')->where('subject_id', $hotel->id)->where('event_type', '!=', 'hotel.created')->pluck('event_type')->all())->toBe(['hotel.settings_updated']);
});

it('records a registration as one entry by the new owner', function () {
    $body = $this->withHeaders(['X-API-KEY' => 'test-api-key'])->postJson('/api/register', [
        'name' => 'Nadia', 'email' => 'nadia@example.test', 'password' => 'Password-123!', 'password_confirmation' => 'Password-123!',
        'hotel' => ['name' => 'Nile View', 'city' => 'Cairo'],
    ])->assertCreated()->json('body');

    $entry = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $body['hotel']['id'])->sole();

    expect($entry->event_type)->toBe('hotel.registered')
        ->and($entry->actor_id)->toBe($body['user']['id'])
        ->and($entry->actor_name)->toBe('Nadia');
});

it('records the hotel losing its default team when the team is deleted', function () {
    $hotel = cmaHotel();
    $this->actingAs(cmaAdmin($hotel));
    $team = Team::create(['hotel_id' => $hotel->id, 'name' => 'Cleaners']);
    Hotel::whereKey($hotel->id)->update(['housekeeping_team_id' => $team->id]);

    $team->delete();

    $entry = EventLog::withoutGlobalScope('hotel')->where('event_type', 'hotel.updated')->sole();

    expect($entry->changes['housekeeping_team_id'])->toBe(['from' => $team->id, 'to' => null]);
});
