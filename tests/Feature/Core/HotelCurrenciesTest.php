<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Money\Currencies;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** An account owner and their hotel, which works in EGP. */
function hcOwner(): array
{
    $hotel = avHotel();
    $hotel->update(['currency' => 'EGP']);
    $owner = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id, 'hotel_group_id' => $hotel->hotel_group_id, 'group_role' => 'owner']);

    return [$owner, $hotel->fresh()];
}

function hcSave($test, User $user, array $values, string $level = 'hotel')
{
    return abPatch($test, $user, "/api/settings/{$level}/general", ['values' => $values]);
}

it('saves the accepted currencies once each, never the hotel\'s own', function () {
    [$owner, $hotel] = hcOwner();

    hcSave($this, $owner, ['accepted_currencies' => ['USD', 'EUR', 'EGP']])->assertOk();

    expect($hotel->fresh()->accepted_currencies)->toBe(['USD', 'EUR'])
        ->and($hotel->fresh()->currencies())->toBe(['EGP', 'USD', 'EUR'])
        ->and(Hotel::find(avHotel()->id)->currencies())->toBe(['USD']);

    hcSave($this, $owner, ['currency' => 'USD'])->assertOk();
    expect($hotel->fresh()->currencies())->toBe(['USD', 'EUR']);

    hcSave($this, $owner, ['accepted_currencies' => []])->assertOk();
    expect($hotel->fresh()->currencies())->toBe(['USD']);

    $logged = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('event_type', 'like', '%settings_updated')->get();
    expect($logged)->not->toBeEmpty()
        ->and(json_encode($logged->pluck('changes')))->toContain('accepted_currencies');
});

it('refuses a code that is not a currency', function (string $level, array $values, string $field) {
    [$owner] = hcOwner();

    hcSave($this, $owner, $values, $level)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'hotel currency' => ['hotel', ['currency' => 'ABC'], 'values.currency'],
    'accepted' => ['hotel', ['accepted_currencies' => ['XYZ']], 'values.accepted_currencies.0'],
    'twice' => ['hotel', ['accepted_currencies' => ['USD', 'USD']], 'values.accepted_currencies.0'],
    'account default' => ['account', ['default_currency' => 'ABC'], 'values.default_currency'],
]);

it('is changed only with the general settings permission', function () {
    [, $hotel] = hcOwner();

    hcSave($this, fdEmployee($hotel, [Permission::HOTELS_VIEW]), ['accepted_currencies' => ['USD']])->assertForbidden();

    expect($hotel->fresh()->accepted_currencies)->toBe([]);
});

it('cannot be written through the hotel record', function () {
    [$owner, $hotel] = hcOwner();

    abPatch($this, $owner, "/api/hotel/{$hotel->id}", ['accepted_currencies' => ['ABC']])
        ->assertUnprocessable()->assertJsonValidationErrors('accepted_currencies');

    expect($hotel->fresh()->accepted_currencies)->toBe([]);
});

it('tells every user of the hotel which currencies it takes', function () {
    [$owner, $hotel] = hcOwner();
    hcSave($this, $owner, ['accepted_currencies' => ['USD']])->assertOk();

    fdGet($this, $owner, "/api/hotel/{$hotel->id}")->assertOk()->assertJsonPath('body.currencies', ['EGP', 'USD']);
    fdGet($this, fdEmployee($hotel, [Permission::HOTELS_VIEW]), '/api/hotel')->assertOk()->assertJsonPath('body.data.0.currencies', ['EGP', 'USD']);
});

it('lists the codes there are to anyone with the API key', function () {
    $this->getJson('/api/currencies')->assertUnauthorized();
    $this->withHeaders(apiHeaders())->getJson('/api/currencies')->assertOk()->assertJsonPath('body', Currencies::codes());

    expect(Currencies::codes())->toContain('EGP', 'USD', 'EUR', 'GBP', 'SAR', 'AED', 'JPY', 'KWD')->not->toContain('DEM');
});
