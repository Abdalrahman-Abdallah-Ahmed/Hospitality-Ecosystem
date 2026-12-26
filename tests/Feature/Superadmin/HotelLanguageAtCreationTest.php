<?php

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Support\Localization\Locale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 053, FR-029: a new account, hotel or registration can name its language,
| and it is in the row when the hotel is created.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('gives a new account a language its hotels inherit', function () {
    $account = blSuperAdmin()->postJson('/api/superadmin/accounts', ['name' => 'Acme', 'slug' => 'acme', 'language' => 'ar'])
        ->assertCreated()
        ->json('body');

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account['id']}/hotels", ['name' => 'Acme Nile', 'slug' => 'acme-nile'])->assertCreated();

    $hotel = Hotel::where('slug', 'acme-nile')->sole();

    expect(Locale::forHotel($hotel))->toBe('ar')
        // Inherited, not copied, so a later change to the account still reaches it.
        ->and(data_get($hotel->settings, 'general.language'))->toBeNull()
        ->and($account)->not->toHaveKey('language');
});

it('gives a new hotel its own language', function () {
    // One account each: a new account's trial allows a single hotel.
    $sea = HotelGroup::create(['name' => 'Sea', 'slug' => 'sea']);
    $account = HotelGroup::create(['name' => 'Town', 'slug' => 'town']);

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$sea->id}/hotels", ['name' => 'Acme Sea', 'slug' => 'acme-sea', 'language' => 'ar'])
        ->assertCreated();
    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'Acme Town', 'slug' => 'acme-town'])
        ->assertCreated();

    expect(Locale::forHotel(Hotel::where('slug', 'acme-sea')->sole()))->toBe('ar')
        ->and(Locale::forHotel($town = Hotel::where('slug', 'acme-town')->sole()))->toBe('en')
        ->and($town->settings)->toBeEmpty();
});

it('gives a registration its language', function () {
    $this->withHeaders(apiHeaders())->postJson('/api/register', [
        'name' => 'Laila',
        'email' => 'laila@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'hotel' => ['name' => 'Laila Hotel', 'city' => 'Cairo', 'language' => 'ar'],
    ])->assertCreated()->assertJsonPath('body.user.locale', 'ar');

    expect(Locale::forHotel(Hotel::where('name', 'Laila Hotel')->sole()))->toBe('ar');
});

it('refuses another language', function () {
    $account = HotelGroup::create(['name' => 'Acme', 'slug' => 'acme']);

    blSuperAdmin()->postJson('/api/superadmin/accounts', ['name' => 'B', 'slug' => 'b', 'language' => 'fr'])
        ->assertStatus(422)->assertJsonValidationErrors('language');
    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'C', 'slug' => 'c', 'language' => 'fr'])
        ->assertStatus(422)->assertJsonValidationErrors('language');
    $this->withHeaders(apiHeaders())->postJson('/api/register', [
        'name' => 'D', 'email' => 'd@example.com', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        'hotel' => ['name' => 'D Hotel', 'city' => 'Cairo', 'language' => 'fr'],
    ])->assertStatus(422)->assertJsonValidationErrors('hotel.language');
});
