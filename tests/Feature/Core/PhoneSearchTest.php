<?php

use App\Enums\UserRole;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 047: a person is found by their phone however it is typed: locally,
| with a plus, with a double zero, or with its country code and nothing else.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function psAdmin(?string $country = 'EG'): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create(['name' => 'Search Hotel '.$admin->id, 'slug' => 'search-hotel-'.$admin->id, 'currency' => 'USD', 'country_code' => $country]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function psGet($test, User $admin, string $uri)
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')->getJson($uri)->assertOk();
}

it('finds a guest by a phone typed any way', function (string $typed) {
    [$admin, $hotel] = psAdmin();
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Hany', 'phone_number' => '+201121212122']);
    Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Other', 'phone_number' => '+201001234567']);

    $ids = collect(psGet($this, $admin, '/api/guest?search='.urlencode($typed))->json('body.data'))->pluck('id');

    expect($ids->all())->toBe([$guest->id]);
})->with(['01121212122', '+201121212122', '201121212122', '+20 112 121 2122', '0020 112 121 2122', '٠١١٢١٢١٢١٢٢']);

it('still searches by name and by part of a number', function () {
    [$admin, $hotel] = psAdmin();
    $guest = Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Hany', 'phone_number' => '+201121212122']);

    foreach (['Hany', '2121', '+2011212'] as $term) {
        expect(collect(psGet($this, $admin, '/api/guest?search='.urlencode($term))->json('body.data'))->pluck('id')->all())->toBe([$guest->id]);
    }
});

it('finds staff by a local phone', function () {
    [$admin, $hotel] = psAdmin();
    $staff = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'phone_number' => '01121212122']);

    $ids = collect(psGet($this, $admin, '/api/users?search=01121212122')->json('body.data'))->pluck('id');

    expect($ids->all())->toBe([$staff->id]);
});

it('finds a user by a local phone in the super admin list, which has no country', function () {
    [, $hotel] = psAdmin();
    $staff = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'phone_number' => '+201121212122']);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    $ids = collect(psGet($this, $superAdmin, '/api/superadmin/users?search=01121212122')->json('body.data'))->pluck('id');

    expect($ids->all())->toBe([$staff->id]);
});

it('never shows another hotel\'s guest in a search', function () {
    [$admin, $hotel] = psAdmin();
    [, $other] = psAdmin();
    Guest::create(['hotel_id' => $other->id, 'first_name' => 'Theirs', 'phone_number' => '+201121212122']);

    expect(psGet($this, $admin, '/api/guest?search=01121212122')->json('body.data'))->toBe([]);
});

it('exports the same guests a phone search lists', function () {
    [$admin, $hotel] = psAdmin();
    Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Hany', 'phone_number' => '+201121212122']);
    Guest::create(['hotel_id' => $hotel->id, 'first_name' => 'Other', 'phone_number' => '+201001234567']);

    $csv = $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->get('/api/guest/export?format=csv&search=01121212122')->assertOk()->streamedContent();

    expect($csv)->toContain('Hany')->not->toContain('Other');
});
