<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 047: a hotel's contact phone and WhatsApp number are saved with their
| country code. The contact phone may also be a short hotline.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function hpnAdmin(?string $country = 'EG'): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create(['name' => 'Contact Hotel '.$admin->id, 'slug' => 'contact-hotel-'.$admin->id, 'currency' => 'USD', 'country_code' => $country]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

function hpnUpdate($test, User $admin, Hotel $hotel, array $payload)
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')->putJson("/api/hotel/{$hotel->id}", $payload);
}

function hpnRegister($test, array $hotel, array $headers = [])
{
    return $test->withHeaders(['X-API-KEY' => 'test-api-key', ...$headers])->postJson('/api/register', [
        'name' => 'Alice Example', 'email' => 'alice-'.uniqid().'@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        'hotel' => ['name' => 'Alice Hotel '.uniqid(), 'city' => 'Cairo', ...$hotel],
    ]);
}

it('completes the contact phone and WhatsApp number of a hotel', function () {
    [$admin, $hotel] = hpnAdmin();

    hpnUpdate($this, $admin, $hotel, ['phone' => '0221234567', 'whatsapp_number' => '01121212122'])
        ->assertOk()
        ->assertJsonPath('body.phone', '+20221234567')
        ->assertJsonPath('body.whatsapp_number', '+201121212122');
});

it('accepts a short hotline as the contact phone only', function () {
    [$admin, $hotel] = hpnAdmin();

    hpnUpdate($this, $admin, $hotel, ['phone' => '16123'])->assertOk()->assertJsonPath('body.phone', '16123');
    hpnUpdate($this, $admin, $hotel, ['whatsapp_number' => '16123'])->assertStatus(422)->assertJsonValidationErrors('whatsapp_number');

    expect($hotel->fresh()->whatsapp_number)->not->toBe('16123');
});

it('uses a country sent in the same request', function () {
    [$admin, $hotel] = hpnAdmin(null);

    hpnUpdate($this, $admin, $hotel, ['phone' => '0221234567'])->assertStatus(422)->assertJsonValidationErrors('phone');

    hpnUpdate($this, $admin, $hotel, ['country_code' => 'EG', 'phone' => '0221234567'])
        ->assertOk()
        ->assertJsonPath('body.phone', '+20221234567');
});

it('saves a hotel at sign-up with its phones completed', function () {
    hpnRegister($this, ['country_code' => 'EG', 'phone' => '0221234567', 'whatsapp_number' => '01121212122'])
        ->assertCreated()
        ->assertJsonPath('body.hotel.phone', '+20221234567')
        ->assertJsonPath('body.hotel.whatsapp_number', '+201121212122');
});

it('reports a sign-up phone problem on the hotel field, creating nothing', function () {
    $users = User::count();

    hpnRegister($this, ['country_code' => 'EG', 'phone' => '0112121', 'whatsapp_number' => '16123'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['hotel.phone', 'hotel.whatsapp_number']);

    $noCountry = hpnRegister($this, ['phone' => '0221234567'])->assertStatus(422);
    expect($noCountry->json('errors')['hotel.phone'][0])->toBe(__('phone.phone_country_unknown', [], 'en'));

    expect(User::count())->toBe($users);
});

it('answers a sign-up phone problem in Arabic when the browser asks for it', function () {
    $response = hpnRegister($this, ['country_code' => 'EG', 'phone' => '0112121'], ['Accept-Language' => 'ar'])->assertStatus(422);

    expect($response->json('errors')['hotel.phone'][0])->toBe(__('phone.phone_unrecognized', [], 'ar'));
});
