<?php

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

// Spec 039: proactive settings are the AI concierge section's `proactive` field.

it('shows every proactive setting at its default, off', function () {
    $hotel = rapHotel();

    rapRequest($this, rapAdmin($hotel), 'GET', '/api/settings/hotel/ai_concierge')
        ->assertOk()
        ->assertJsonPath('body.proactive.value.enabled', false)
        ->assertJsonPath('body.proactive.value.quiet_hours', ['start' => '21:00', 'end' => '09:00'])
        ->assertJsonPath('body.proactive.value.daily_cap', 1)
        ->assertJsonPath('body.proactive.value.triggers.first_morning', true)
        ->assertJsonPath('body.proactive.source', 'default');
});

it('merges a partial update over the stored settings', function () {
    $hotel = rapHotel();
    $admin = rapAdmin($hotel);
    $uri = '/api/settings/hotel/ai_concierge';

    rapRequest($this, $admin, 'PATCH', $uri, ['values' => ['proactive' => ['enabled' => true]]])->assertOk();
    rapRequest($this, $admin, 'PATCH', $uri, ['values' => ['proactive' => ['quiet_hours' => ['start' => '22:30'], 'triggers' => ['mid_stay' => false]]]])
        ->assertOk()
        ->assertJsonPath('body.proactive.value.enabled', true)
        ->assertJsonPath('body.proactive.value.quiet_hours', ['start' => '22:30', 'end' => '09:00'])
        ->assertJsonPath('body.proactive.value.triggers.mid_stay', false)
        ->assertJsonPath('body.proactive.value.triggers.first_morning', true);
});

it('refuses invalid or unknown settings', function (array $settings) {
    $hotel = rapHotel();

    rapRequest($this, rapAdmin($hotel), 'PATCH', '/api/settings/hotel/ai_concierge', ['values' => ['proactive' => $settings]])->assertStatus(422);

    expect($hotel->fresh()->settings)->toBe([]);
})->with([
    'bad time' => [['quiet_hours' => ['start' => '25:00']]],
    'cap too low' => [['daily_cap' => 0]],
    'cap too high' => [['daily_cap' => 4]],
    'hours before too high' => [['reminder' => ['hours_before' => 25]]],
    'unknown key' => [['send_at_midnight' => true]],
    'unknown trigger' => [['triggers' => ['birthday' => true]]],
]);

it('leaves proactive settings to the AI concierge settings permission', function () {
    $hotel = rapHotel();
    $uri = '/api/settings/hotel/ai_concierge';
    $without = array_values(array_filter(Permission::cases(), fn (Permission $p) => $p !== Permission::AI_CONCIERGE_SETTINGS_UPDATE));

    rapRequest($this, rapEmployee($hotel, $without), 'PATCH', $uri, ['values' => ['proactive' => ['enabled' => true]]])->assertForbidden();
    expect($hotel->fresh()->proactiveSettings()->enabled)->toBeFalse();

    rapRequest($this, rapEmployee($hotel, [Permission::AI_CONCIERGE_SETTINGS_UPDATE]), 'PATCH', $uri, ['values' => ['proactive' => ['enabled' => true]]])->assertOk();
    expect($hotel->fresh()->proactiveSettings()->enabled)->toBeTrue();
});

it('lets a hotel inherit proactive settings from its account', function () {
    $hotel = rapHotel();
    $account = $hotel->hotelGroup;
    $account->forceFill(['settings' => ['ai_concierge' => ['proactive' => ['enabled' => true, 'daily_cap' => 2]]]])->save();

    $settings = $hotel->fresh()->proactiveSettings();

    expect($settings->enabled)->toBeTrue()
        ->and($settings->dailyCap)->toBe(2)
        ->and($settings->quietStart)->toBe('21:00');
});
