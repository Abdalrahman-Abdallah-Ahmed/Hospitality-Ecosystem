<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Resources\HotelGroupResource;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function hotelApiHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function hotelFor(User $owner, array $overrides = []): Hotel
{
    $hotel = Hotel::create(array_merge([
        'name' => 'Grand Harbor Hotel',
        'slug' => 'grand-harbor-'.$owner->id,
        'currency' => 'USD',
    ], $overrides));

    $owner->update(['hotel_id' => $owner->hotel_id ?? $hotel->id]);

    return $hotel;
}

// index

it('rejects an unauthenticated index request', function () {
    $this->withHeaders(hotelApiHeaders())->getJson('/api/hotel')
        ->assertStatus(401);
});

it('lists only the hotels an admin can reach', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $own = hotelFor($admin);
    $admin->update(['hotel_id' => $own->id]);
    hotelFor(User::factory()->role(UserRole::ADMIN)->create());

    $response = $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/hotel')
        ->assertOk();

    expect(collect($response->json('body.data'))->pluck('id')->all())->toBe([$own->id])
        ->and($response->json('body.data.0'))->toHaveKey('housekeeping_team_id');
});

it('lists an empty page for an admin with no hotels', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    hotelFor(User::factory()->role(UserRole::ADMIN)->create());

    $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/hotel')
        ->assertOk()
        ->assertJsonCount(0, 'body.data');
});

it('leaves a suspended hotel out of the list of a user who has others', function () {
    [, $a, $b] = spAccount();
    $admin = spUser($a, [$b]);
    spSuspend($a);

    $response = spRequest($this, $admin, 'GET', '/api/hotel')->assertOk();

    expect(collect($response->json('body.data'))->pluck('id')->all())->toBe([$b->id]);
});

it('gives an employee with hotels.view a short record of their own hotels', function () {
    [, $a, $b] = spAccount();
    [, $other] = spAccount('other');
    $role = StaffRole::create(['hotel_id' => $a->id, 'name' => 'Desk', 'permissions' => [Permission::HOTELS_VIEW->value]]);
    $employee = spUser($a, [$b], UserRole::EMPLOYEE, ['staff_role_id' => $role->id]);

    $response = spRequest($this, $employee, 'GET', '/api/hotel')->assertOk();
    $rows = collect($response->json('body.data'));

    expect($rows->pluck('id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all())
        ->and($rows->pluck('id')->all())->not->toContain($other->id)
        ->and(array_keys($rows->first()))->toBe(['id', 'name', 'slug', 'timezone', 'currency', 'currencies', 'city']);
});

it('lets an employee search, filter and sort only on the short record', function () {
    [, $a] = spAccount();
    $a->update(['email' => 'secret@example.com', 'city' => 'Cairo']);
    $role = StaffRole::create(['hotel_id' => $a->id, 'name' => 'Desk', 'permissions' => [Permission::HOTELS_VIEW->value]]);
    $employee = spUser($a, role: UserRole::EMPLOYEE, attributes: ['staff_role_id' => $role->id]);

    spRequest($this, $employee, 'GET', '/api/hotel?filter[email]=secret@example.com')
        ->assertUnprocessable()->assertJsonValidationErrors('filter.email');
    spRequest($this, $employee, 'GET', '/api/hotel?sort=email')
        ->assertUnprocessable()->assertJsonValidationErrors('sort');
    spRequest($this, $employee, 'GET', '/api/hotel?search=secret')
        ->assertOk()->assertJsonCount(0, 'body.data');

    spRequest($this, $employee, 'GET', '/api/hotel?search=Cairo')->assertOk()->assertJsonCount(1, 'body.data');
    spRequest($this, $employee, 'GET', '/api/hotel?filter[city]=Cairo&sort=-name')->assertOk()->assertJsonCount(1, 'body.data');
});

it('opens only the list with hotels.view', function () {
    [, $a] = spAccount();
    $role = StaffRole::create(['hotel_id' => $a->id, 'name' => 'Desk', 'permissions' => [Permission::HOTELS_VIEW->value]]);
    $employee = spUser($a, role: UserRole::EMPLOYEE, attributes: ['staff_role_id' => $role->id]);

    spRequest($this, $employee, 'GET', "/api/hotel/{$a->id}")->assertForbidden();
    spRequest($this, $employee, 'PUT', "/api/hotel/{$a->id}", ['city' => 'Cairo'])->assertForbidden();
});

it('refuses a super admin\'s own token on the tenant hotel routes, and changes nothing', function () {
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $hotel = hotelFor(User::factory()->role(UserRole::ADMIN)->create());
    $call = fn (string $method, string $uri, array $body = []) => $this->withHeaders(hotelApiHeaders())->actingAs($superAdmin, 'sanctum')
        ->json($method, $uri, $body);

    assertSuperAdminRefused($call('GET', '/api/hotel'));
    assertSuperAdminRefused($call('GET', "/api/hotel/{$hotel->id}"));
    assertSuperAdminRefused($call('PUT', "/api/hotel/{$hotel->id}", ['name' => 'Reassigned']));

    expect($hotel->fresh()->name)->not->toBe('Reassigned');
});

// Creating and deleting a hotel moved to /api/superadmin (spec 023), where
// Superadmin/HotelAdministrationTest covers them.

it('has no way to create or delete a hotel on the tenant endpoints, for anyone', function (UserRole $role) {
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($owner);
    $caller = $role === UserRole::ADMIN ? $owner : User::factory()->role($role)->create();

    $this->withHeaders(hotelApiHeaders())->actingAs($caller, 'sanctum')
        ->postJson('/api/hotel', ['name' => 'New', 'slug' => 'new'])
        ->assertStatus(405);

    $this->withHeaders(hotelApiHeaders())->actingAs($caller, 'sanctum')
        ->deleteJson("/api/hotel/{$hotel->id}")
        ->assertStatus(405);

    expect(Hotel::find($hotel->id))->not->toBeNull()
        ->and(Hotel::where('slug', 'new')->exists())->toBeFalse();
})->with([
    'an admin' => UserRole::ADMIN,
    'a super admin' => UserRole::SUPER_ADMIN,
]);

// show

it('rejects an unauthenticated show request', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);

    $this->withHeaders(hotelApiHeaders())->getJson("/api/hotel/{$hotel->id}")
        ->assertStatus(401);
});

it('lets the owning admin view their own hotel', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);

    $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson("/api/hotel/{$hotel->id}")
        ->assertOk()
        ->assertJsonPath('body.id', $hotel->id);
});

it('rejects an admin viewing a hotel they do not own', function () {
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $stranger = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($owner);

    $this->withHeaders(hotelApiHeaders())->actingAs($stranger, 'sanctum')
        ->getJson("/api/hotel/{$hotel->id}")
        ->assertStatus(403);
});

it('rejects a worker from viewing a hotel', function () {
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $worker = User::factory()->role(UserRole::EMPLOYEE)->create();
    $hotel = hotelFor($owner);

    $this->withHeaders(hotelApiHeaders())->actingAs($worker, 'sanctum')
        ->getJson("/api/hotel/{$hotel->id}")
        ->assertStatus(403);
});

// update

it('lets the owning admin update their own hotel', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin, ['name' => 'Old Name']);

    $response = $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", ['name' => 'New Name']);

    $response->assertOk()->assertJsonPath('body.name', 'New Name');
});

it('rejects an admin updating a hotel they do not own', function () {
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $stranger = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($owner);

    $this->withHeaders(hotelApiHeaders())->actingAs($stranger, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", ['name' => 'Hijacked'])
        ->assertStatus(403);

    expect($hotel->fresh()->name)->not->toBe('Hijacked');
});

it('ignores owner and account on a tenant hotel update', function () {
    $owner = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($owner);
    $account = $hotel->hotel_group_id;
    $elsewhere = HotelGroup::create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);

    $this->withHeaders(hotelApiHeaders())->actingAs($owner, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", [
            'name' => 'Renamed',
            'hotel_group_id' => $elsewhere->id,
        ])
        ->assertOk()
        ->assertJsonPath('body.name', 'Renamed');

    $fresh = $hotel->fresh();

    expect($fresh->hotel_group_id)->toBe($account);
});

it('never writes settings sent on a tenant hotel update', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);
    $before = $hotel->fresh()->settings;

    $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", [
            'name' => 'Renamed',
            'settings' => ['general' => ['branding' => ['logo_path' => 'settings/hotel/other/x.png']]],
        ])
        ->assertOk();

    expect($hotel->fresh()->settings)->toBe($before);
});

it('leaves the account settings out of the account record', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $group = hotelFor($admin)->hotelGroup;
    $group->forceFill(['settings' => ['credit_budget' => ['hotel_limits' => ['x' => 1]]]])->save();

    expect(HotelGroupResource::make($group)->resolve())->not->toHaveKey('settings');
});

it('refuses a slug a soft-deleted hotel holds, without a server error', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);
    hotelFor(User::factory()->role(UserRole::ADMIN)->create(), ['slug' => 'gone'])->delete();

    $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", ['slug' => 'gone'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);

    expect($hotel->fresh()->slug)->not->toBe('gone');
});

// Spec 039: the settings moved to /api/settings (FR-007, quickstart Q7).

it('refuses each moved setting on the hotel record, naming its section', function (string $field, mixed $value, string $section) {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);

    $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->putJson("/api/hotel/{$hotel->id}", [$field => $value, 'name' => 'Renamed'])
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field])
        ->assertJsonPath("errors.{$field}.0", __('settings.errors.moved_field', ['field' => $field, 'section' => __("settings.sections.{$section}.label")]));

    expect($hotel->fresh()->name)->toBe('Grand Harbor Hotel');
})->with([
    ['branding', ['primary_color' => '#000000'], 'general'],
    ['currency', 'EUR', 'general'],
    ['timezone', 'Europe/Paris', 'general'],
    ['ai_preferences', ['tone' => 'warm'], 'ai_concierge'],
    ['proactive_settings', ['enabled' => true], 'ai_concierge'],
    ['guest_memories_enabled', false, 'operations'],
    ['inspection_required', true, 'operations'],
    ['housekeeping_team_id', null, 'operations'],
    ['cleaning_task_category_id', null, 'operations'],
    ['inspection_task_category_id', null, 'operations'],
    ['maintenance_team_id', null, 'operations'],
    ['maintenance_task_category_id', null, 'operations'],
]);

it('no longer returns the moved settings on the hotel record', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = hotelFor($admin);

    $body = $this->withHeaders(hotelApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson("/api/hotel/{$hotel->id}")->assertOk()->json('body');

    expect(array_intersect_key($body, array_flip(['branding', 'ai_preferences', 'proactive_settings'])))->toBe([]);
});
