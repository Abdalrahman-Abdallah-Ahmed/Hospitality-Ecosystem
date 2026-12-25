<?php

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Spec 050, FR-017: the unified log shows security events, so only hotel
 * admins read it. No permission grants it, unlike record history.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

dataset('log routes', ['/api/event-log', '/api/event-log/filters']);

it('is open to a hotel admin', function (string $uri) {
    cmaRequest($this, cmaAdmin(cmaHotel()), 'GET', $uri)->assertOk();
})->with('log routes');

it('refuses an employee whose role grants every permission', function (string $uri) {
    cmaRequest($this, cmaEmployee(cmaHotel(), Permission::cases()), 'GET', $uri)->assertForbidden();
})->with('log routes');

it('refuses a super admin on their own token', function (string $uri) {
    assertSuperAdminRefused(cmaRequest($this, imSuperAdmin(), 'GET', $uri));
})->with('log routes');

it('is open to an impersonated admin', function (string $uri) {
    $token = impersonationTokenFor($this, imSuperAdmin(), cmaAdmin(cmaHotel()));

    imRequest($this, $token, 'GET', $uri)->assertOk();
})->with('log routes');
