<?php

use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\User;
use App\Services\Superadmin\HotelAdministration;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 039, User Story 1: the account level. The owner writes it, the
| account's admins read it, and the account's default currency and timezone
| only pre-fill new hotels (FR-002, FR-005a; quickstart Q2, Q4).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @return array{0: User, 1: Hotel, 2: User} the owner, their hotel and an admin of it who is not the owner */
function astAccount(): array
{
    [$owner, $hotel] = hsOwner('Account Hotel');
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);

    return [$owner, $hotel, $admin];
}

it('pre-fills new hotels with the account currency and never changes existing ones', function () {
    [$owner, $hotel] = astAccount();
    $hotel->forceFill(['currency' => 'EGP'])->saveQuietly();

    spRequest($this, $owner, 'PATCH', '/api/settings/account/general', ['values' => ['default_currency' => 'USD']])->assertOk()
        ->assertJsonPath('body.default_currency.value', 'USD');

    expect($hotel->fresh()->currency)->toBe('EGP')
        ->and($hotel->hotelGroup->fresh()->default_currency)->toBe('USD');

    // The trial allows one hotel: raise it so a second can be created.
    $hotel->hotelGroup->subscription()->update(['trial_hotel_limit' => 5]);
    $created = app(HotelAdministration::class)->create($hotel->hotelGroup->fresh(), ['name' => 'New One', 'slug' => 'new-one-'.uniqid()]);
    expect($created->currency)->toBe('USD');
});

it('lets the account admins read the account level and only the owner change it', function () {
    [$owner, , $admin] = astAccount();

    spRequest($this, $admin, 'GET', '/api/settings/account')->assertOk()->assertJsonStructure(['body' => ['sections' => ['general']]]);
    spRequest($this, $admin, 'GET', '/api/settings/account/general')->assertOk();
    spRequest($this, $admin, 'PATCH', '/api/settings/account/general', ['values' => ['language' => 'ar']])->assertForbidden();

    spRequest($this, $owner, 'PATCH', '/api/settings/account/general', ['values' => ['language' => 'ar']])->assertOk()
        ->assertJsonPath('body.language.value', 'ar')
        ->assertJsonPath('body.language.source', 'account');

    $event = EventLog::query()->where('event_type', 'hotel_group.settings_updated')->sole();
    expect($event->context['level'])->toBe('account')
        ->and($event->changes['language'])->toBe(['from' => 'en', 'to' => 'ar']);
});

it('refuses employees, and the owner of another account', function () {
    [, $hotel] = astAccount();
    [$otherOwner] = hsOwner('Elsewhere');
    $employee = fdEmployee($hotel, []);

    spRequest($this, $employee, 'GET', '/api/settings/account')->assertForbidden();

    spRequest($this, $otherOwner, 'PATCH', '/api/settings/account/general', ['values' => ['language' => 'ar']])->assertOk();
    expect($hotel->hotelGroup->fresh()->settings['general']['language'] ?? null)->toBeNull();
});

it('puts an account-wide change in the log of each of its hotels, and no other (spec 050)', function () {
    [$owner, $hotel] = astAccount();
    $second = Hotel::create(['name' => 'Second', 'slug' => 'second-'.uniqid(), 'hotel_group_id' => $hotel->hotel_group_id]);
    [, $elsewhere] = hsOwner('Elsewhere Hotel');

    cmaRequest($this, $owner, 'PATCH', '/api/settings/account/general', ['values' => ['language' => 'ar']])->assertOk();

    $rows = EventLog::withoutGlobalScope('hotel')->where('event_type', 'hotel_group.settings_updated')->get();

    expect($rows->pluck('hotel_id')->sort()->values()->all())->toBe(collect([$hotel->id, $second->id])->sort()->values()->all())
        ->and($rows->pluck('context.change_id')->unique())->toHaveCount(1)
        ->and($rows->pluck('hotel_id'))->not->toContain($elsewhere->id);

    $entry = cmaRequest($this, $owner, 'GET', '/api/event-log?event_type=hotel_group.settings_updated')->assertOk()->json('body.data.0');

    expect($entry['account_wide'])->toBeTrue()->and($entry['subject']['type'])->toBe('hotel-account');
});
