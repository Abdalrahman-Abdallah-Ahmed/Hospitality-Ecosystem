<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\EventLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 033 FR-016: every setup endpoint is for the account owner alone.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/**
 * Every setup endpoint with a body that would pass validation, so a refusal
 * can only come from the owner check.
 *
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function hsEndpoints(): array
{
    $answers = ['property_type' => 'hostel'];

    return [
        ['GET', '/api/hotel-setup', []],
        ['GET', '/api/hotel-setup/catalog', []],
        ['POST', '/api/hotel-setup/recommendation', $answers],
        ['POST', '/api/hotel-setup/room-preview', ['preset' => 'hostel', 'rooms' => [['key' => 'room_type.private_double', 'count' => 1]], 'numbering' => ['format' => 'automatic']]],
        ['POST', '/api/hotel-setup', ['answers' => $answers, 'preset' => 'hostel']],
        ['DELETE', '/api/hotel-setup', []],
        ['POST', '/api/hotel-setup/dismiss', []],
    ];
}

it('lets the owner read their hotel setup', function () {
    [$owner] = hsOwner();

    hsCall($owner, 'GET', '/api/hotel-setup')
        ->assertOk()
        ->assertJsonPath('body.status', 'not_completed')
        ->assertJsonPath('body.reminder_dismissed', false)
        ->assertJsonPath('body.undo.available', false);
});

it('refuses every setup endpoint to an admin who is not the owner', function () {
    [, $hotel] = hsOwner();
    $admin = spUser($hotel);

    foreach (hsEndpoints() as [$method, $uri, $body]) {
        hsCall($admin, $method, $uri, $body)->assertForbidden();
    }
});

it('refuses every setup endpoint to an employee holding every permission', function () {
    [, $hotel] = hsOwner();
    $employee = fdEmployee($hotel, Permission::cases());

    foreach (hsEndpoints() as [$method, $uri, $body]) {
        hsCall($employee, $method, $uri, $body)->assertForbidden();
    }
});

it('refuses the owner of another account working in this hotel', function () {
    [, $hotel] = hsOwner('First Account Hotel');
    [$otherOwner] = hsOwner('Second Account Hotel');

    foreach (hsEndpoints() as [$method, $uri, $body]) {
        expect(hsCall($otherOwner, $method, $uri, $body, $hotel)->status())->toBeIn([403, 404]);
    }
});

it('refuses a super admin token on every setup endpoint', function () {
    hsOwner();
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    foreach (hsEndpoints() as [$method, $uri, $body]) {
        hsCall($superAdmin, $method, $uri, $body)->assertForbidden();
    }
});

it('lets a super admin impersonating the owner apply, recorded with the super admin as actor', function () {
    [$owner, $hotel] = hsOwner();
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $token = impersonationTokenFor($this, $superAdmin, $owner);

    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->postJson('/api/hotel-setup', ['answers' => ['property_type' => 'hostel'], 'preset' => 'hostel'])
        ->assertCreated();

    $event = EventLog::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->where('event_type', 'hotel_setup.applied')->sole();

    expect($event->actor_id)->toBe($superAdmin->id)
        ->and($event->context['impersonated_user_id'] ?? null)->toBe($owner->id);
});
