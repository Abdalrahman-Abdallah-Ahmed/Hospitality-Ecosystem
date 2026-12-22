<?php

use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/*
| Spec 047: what a super admin saves for a user or a hotel is completed with
| the country of the hotel it belongs to, and refused when it cannot be.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function pnaAs($test)
{
    return $test->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

function pnaHotel(?string $country = 'EG'): Hotel
{
    $account = HotelGroup::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid()]);

    return Hotel::create(['hotel_group_id' => $account->id, 'name' => 'Harbor '.uniqid(), 'slug' => 'harbor-'.uniqid(), 'country_code' => $country]);
}

it('completes a user\'s phone with the target hotel\'s country, and the audit trail holds the full number', function () {
    $hotel = pnaHotel();

    $id = pnaAs($this)->postJson('/api/superadmin/users', [
        'name' => 'Nadia', 'email' => 'nadia@example.test', 'role' => 'admin', 'hotel_id' => $hotel->id, 'phone_number' => '01121212122',
    ])->assertCreated()->assertJsonPath('body.phone_number', '+201121212122')->json('body.id');

    pnaAs($this)->putJson("/api/superadmin/users/{$id}", ['phone_number' => '01001234567'])
        ->assertOk()
        ->assertJsonPath('body.phone_number', '+201001234567');

    $event = EventLog::withoutGlobalScopes()->where('event_type', 'platform.user.updated')->where('subject_id', $id)->sole();
    expect(json_encode($event->changes))->toContain('+201001234567')->not->toContain('"01001234567"');
});

it('refuses a user phone that cannot be completed, creating nothing', function () {
    $noCountry = pnaHotel(null);

    pnaAs($this)->postJson('/api/superadmin/users', [
        'name' => 'Nadia', 'email' => 'nadia@example.test', 'role' => 'admin', 'hotel_id' => $noCountry->id, 'phone_number' => '01121212122',
    ])->assertStatus(422)->assertJsonValidationErrors('phone_number');

    expect(User::where('email', 'nadia@example.test')->exists())->toBeFalse();
});

it('completes a hotel\'s phones when a super admin creates it', function () {
    $account = HotelGroup::create(['name' => 'Acme', 'slug' => 'acme-hotels']);

    pnaAs($this)->postJson("/api/superadmin/accounts/{$account->id}/hotels", [
        'name' => 'Harbor', 'slug' => 'harbor', 'country_code' => 'EG', 'phone' => '0221234567', 'whatsapp_number' => '01121212122',
    ])->assertCreated()
        ->assertJsonPath('body.phone', '+20221234567')
        ->assertJsonPath('body.whatsapp_number', '+201121212122');

    $other = HotelGroup::create(['name' => 'Other', 'slug' => 'acme-other']);

    pnaAs($this)->postJson("/api/superadmin/accounts/{$other->id}/hotels", [
        'name' => 'Marina', 'slug' => 'marina', 'phone' => '0221234567',
    ])->assertStatus(422)->assertJsonValidationErrors('phone');

    expect(Hotel::where('slug', 'marina')->exists())->toBeFalse();
});

it('needs the full number for a user with no hotel', function () {
    $user = User::factory()->create(['hotel_id' => null, 'phone_number' => null]);

    expect(fn () => $user->update(['phone_number' => '01121212122']))->toThrow(ValidationException::class);
});
