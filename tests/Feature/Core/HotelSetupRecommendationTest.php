<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033 FR-006/FR-007: the detection rules, first match wins.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('recommends the matching preset for each property card', function (array $answers, string $preset, string $rule) {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/recommendation', $answers)
        ->assertOk()
        ->assertJsonPath('body.preset', $preset)
        ->assertJsonPath('body.rule', $rule);
})->with([
    'hostel' => [['property_type' => 'hostel'], 'hostel', 'hostel'],
    'apartments' => [['property_type' => 'apartments'], 'serviced_apartments', 'apartments'],
    'resort' => [['property_type' => 'resort'], 'resort', 'resort'],
    'camp' => [['property_type' => 'camp'], 'camp', 'camp'],
    'bnb' => [['property_type' => 'bnb'], 'small_hotel', 'bnb'],
    'mid-size hotel' => [['property_type' => 'hotel', 'size' => 'from_21_to_80', 'facilities' => []], 'city_hotel', 'default'],
    'large hotel' => [['property_type' => 'hotel', 'size' => 'over_80'], 'city_hotel', 'default'],
    'hotel with one facility' => [['property_type' => 'hotel', 'size' => 'over_80', 'facilities' => ['spa']], 'city_hotel', 'default'],
]);

it('recommends a small hotel for a hotel of up to 20 rooms, with the reason', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/recommendation', ['property_type' => 'hotel', 'size' => 'up_to_20'])
        ->assertOk()
        ->assertJsonPath('body.preset', 'small_hotel')
        ->assertJsonPath('body.rule', 'hotel_small')
        ->assertJsonPath('body.reason', 'Recommended because you have up to 20 rooms.');
});

it('recommends a resort for a hotel with two leisure facilities, even when it is small', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/recommendation', [
        'property_type' => 'hotel', 'size' => 'up_to_20', 'facilities' => ['spa', 'tours'],
    ])
        ->assertOk()
        ->assertJsonPath('body.preset', 'resort')
        ->assertJsonPath('body.rule', 'hotel_leisure');
});

it('rejects answers that are missing, unknown or asked of the wrong property type', function (array $answers, string $field) {
    [$owner] = hsOwner();

    hsCall($owner, 'POST', '/api/hotel-setup/recommendation', $answers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no property type' => [[], 'property_type'],
    'unknown property type' => [['property_type' => 'castle'], 'property_type'],
    'hotel without size' => [['property_type' => 'hotel'], 'size'],
    'unknown size' => [['property_type' => 'hotel', 'size' => 'huge'], 'size'],
    'unknown facility' => [['property_type' => 'hotel', 'size' => 'up_to_20', 'facilities' => ['casino']], 'facilities.0'],
    'size for a hostel' => [['property_type' => 'hostel', 'size' => 'up_to_20'], 'size'],
    'facilities for a hostel' => [['property_type' => 'hostel', 'facilities' => ['spa']], 'facilities'],
    'size for a camp' => [['property_type' => 'camp', 'size' => 'up_to_20'], 'size'],
]);
