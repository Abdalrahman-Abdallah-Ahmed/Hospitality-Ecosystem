<?php

use App\Enums\GroupRole;
use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 053: the three refusals a client used to recognise by their English text
| now carry a reason, the same in every language.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

dataset('request languages', ['en', 'ar']);

it('marks a super admin\'s own token on a hotel route', function (string $locale) {
    $superAdmin = imSuperAdmin();

    spRequest($this, $superAdmin, 'GET', '/api/team', headers: ['X-Locale' => $locale])
        ->assertForbidden()
        ->assertJsonPath('body.reason', 'super_admin_token')
        ->assertJsonPath('message', __('Super admins use /api/superadmin.', [], $locale));
})->with('request languages');

it('marks a refused action, from a policy or from a controller', function (string $locale) {
    [, $hotel] = spAccount();
    $employee = spUser($hotel, role: UserRole::EMPLOYEE);

    spRequest($this, $employee, 'GET', '/api/users', headers: ['X-Locale' => $locale])
        ->assertForbidden()
        ->assertJsonPath('body.reason', 'unauthorized')
        ->assertJsonPath('message', __('This action is unauthorized.', [], $locale));

    spRequest($this, $employee, 'GET', '/api/superadmin/accounts', headers: ['X-Locale' => $locale])
        ->assertForbidden()
        ->assertJsonPath('body.reason', 'unauthorized');
})->with('request languages');

it('marks a second owner for an account', function (string $locale) {
    [$account, $hotel] = spAccount();
    $superAdmin = imSuperAdmin();
    spUser($hotel, attributes: ['hotel_group_id' => $account->id, 'group_role' => GroupRole::OWNER]);
    $second = spUser($hotel);

    spRequest($this, $superAdmin, 'PUT', "/api/superadmin/users/{$second->id}/access", ['group_role' => GroupRole::OWNER->value], ['X-Locale' => $locale])
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'account_has_owner')
        ->assertJsonPath('message', __('This account already has an owner.', [], $locale));
})->with('request languages');
