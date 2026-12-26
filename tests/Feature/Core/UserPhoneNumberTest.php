<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
| Spec 047: a staff member's phone is saved with its country code, and is
| unique by its digits, however it was typed.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function upnAdmin(?string $country = 'EG'): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create(['name' => 'Staff Hotel '.$admin->id, 'slug' => 'staff-hotel-'.$admin->id, 'currency' => 'USD', 'country_code' => $country]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function upnCall($test, User $admin, string $method, string $uri, array $payload = [])
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')->json($method, $uri, $payload);
}

it('completes a local number when a user is created or changed', function () {
    [$admin, $hotel] = upnAdmin();

    $created = upnCall($this, $admin, 'POST', '/api/users', [
        'hotel_id' => $hotel->id, 'name' => 'New Hire', 'email' => 'hire@example.test', 'password' => 'Password123!', 'phone_number' => '01121212122',
    ])->assertCreated()->assertJsonPath('body.phone_number', '+201121212122');

    upnCall($this, $admin, 'PUT', '/api/users/'.$created->json('body.id'), ['phone_number' => '01001234567'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '+201001234567');
});

it('refuses a number that cannot be completed, in either of the two ways', function () {
    [$admin, $hotel] = upnAdmin();
    [$noCountryAdmin, $noCountryHotel] = upnAdmin(null);

    upnCall($this, $admin, 'POST', '/api/users', [
        'hotel_id' => $hotel->id, 'name' => 'New Hire', 'email' => 'hire@example.test', 'password' => 'Password123!', 'phone_number' => '0112121',
    ])->assertStatus(422)->assertJsonPath('errors.phone_number.0', __('phone.phone_unrecognized', [], 'en'));

    upnCall($this, $noCountryAdmin, 'POST', '/api/users', [
        'hotel_id' => $noCountryHotel->id, 'name' => 'New Hire', 'email' => 'hire2@example.test', 'password' => 'Password123!', 'phone_number' => '01121212122',
    ])->assertStatus(422)->assertJsonPath('errors.phone_number.0', __('phone.phone_country_unknown', [], 'en'));

    expect(User::where('email', 'like', 'hire%')->count())->toBe(0);
});

it('answers already taken, not a server error, when another user holds the number in any form', function () {
    [$admin, $hotel] = upnAdmin();
    User::factory()->create(['hotel_id' => $hotel->id, 'phone_number' => '+201121212122']);

    upnCall($this, $admin, 'POST', '/api/users', [
        'hotel_id' => $hotel->id, 'name' => 'Twin', 'email' => 'twin@example.test', 'password' => 'Password123!', 'phone_number' => '01121212122',
    ])->assertStatus(422)->assertJsonValidationErrors('phone_number');

    expect(User::where('email', 'twin@example.test')->exists())->toBeFalse();
});

it('saves a user whose old number would collide once completed, leaving the number as it is', function () {
    [$admin, $hotel] = upnAdmin();
    User::factory()->create(['hotel_id' => $hotel->id, 'phone_number' => '+201121212122']);
    $old = User::factory()->create(['hotel_id' => $hotel->id, 'phone_number' => '+201001234567']);
    DB::table('users')->where('id', $old->id)->update(['phone_number' => '01121212122']);

    upnCall($this, $admin, 'PUT', "/api/users/{$old->id}", ['name' => 'Renamed'])->assertOk();

    expect($old->fresh()->name)->toBe('Renamed')
        ->and($old->fresh()->phone_number)->toBe('01121212122');
});

it('needs the full number when the user has no hotel', function () {
    $user = User::factory()->create(['hotel_id' => null, 'phone_number' => null]);

    expect(fn () => $user->update(['phone_number' => '01121212122']))
        ->toThrow(ValidationException::class);

    $user->update(['phone_number' => '+201121212122']);
    expect($user->fresh()->phone_number)->toBe('+201121212122');
});

it('uses the stored home hotel for the country, not the hotel the request works in', function () {
    [$admin, $home] = upnAdmin('EG');
    $other = Hotel::create(['name' => 'Other', 'slug' => 'other-'.$admin->id, 'currency' => 'USD', 'country_code' => 'DE']);

    // What UseChosenHotel does for the length of a request (spec 025).
    $admin->setRelation('hotel', $other);
    $admin->update(['phone_number' => '01121212122']);

    expect($admin->fresh()->phone_number)->toBe('+201121212122')
        ->and($admin->hotel_id)->toBe($home->id);
});

it('saves a number typed with Arabic-Indic digits in Western ones (spec 053)', function () {
    [$admin, $hotel] = upnAdmin();

    upnCall($this, $admin, 'POST', '/api/users', [
        'hotel_id' => $hotel->id, 'name' => 'New Hire', 'email' => 'arabic@example.test', 'password' => 'Password123!', 'phone_number' => '٠١١٢١٢١٢١٢٢',
    ])->assertCreated()->assertJsonPath('body.phone_number', '+201121212122');
});
