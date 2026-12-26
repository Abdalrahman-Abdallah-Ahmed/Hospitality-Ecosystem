<?php

use App\Models\EventLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 053: a super admin's own token is refused on the hotel routes, so they
| save their language on a route of their own.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('saves a super admin\'s language and returns to English', function () {
    $superAdmin = imSuperAdmin();

    spRequest($this, $superAdmin, 'PATCH', '/api/superadmin/settings/me', ['language' => 'ar'])
        ->assertOk()
        ->assertJsonPath('body', ['locale' => 'ar', 'locale_choice' => 'ar']);

    spRequest($this, $superAdmin, 'GET', '/api/user')
        ->assertOk()
        ->assertJsonPath('body.locale', 'ar')
        ->assertJsonPath('body.locale_choice', 'ar');

    expect(EventLog::where('event_type', 'user.settings_updated')->where('subject_id', $superAdmin->id)->sole()->changes)
        ->toMatchArray(['locale' => ['from' => null, 'to' => 'ar']]);

    spRequest($this, $superAdmin, 'PATCH', '/api/superadmin/settings/me', ['language' => null])
        ->assertOk()
        ->assertJsonPath('body', ['locale' => 'en', 'locale_choice' => null]);
});

it('refuses another language and a hotel user', function () {
    $superAdmin = imSuperAdmin();

    spRequest($this, $superAdmin, 'PATCH', '/api/superadmin/settings/me', ['language' => 'fr'])->assertStatus(422);
    spRequest($this, $superAdmin, 'PATCH', '/api/superadmin/settings/me', [])->assertStatus(422);

    [, $hotel] = spAccount();

    spRequest($this, spUser($hotel), 'PATCH', '/api/superadmin/settings/me', ['language' => 'ar'])->assertForbidden();
});
