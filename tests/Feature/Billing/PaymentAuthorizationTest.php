<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Impersonation\CurrentImpersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, FR-009, FR-010: admins of the account see orders and payments; only
| the owner pays, and never from a support session.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    pyFake();
});

function paStaff(User $owner, UserRole $role): User
{
    return User::factory()->role($role)->create(['hotel_id' => $owner->hotel_id, 'hotel_group_id' => $owner->hotel_group_id]);
}

it('lets admins see orders and payments but only the owner pay (FR-009, FR-010)', function () {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $admin = paStaff($owner, UserRole::ADMIN);
    $employee = paStaff($owner, UserRole::EMPLOYEE);

    blCall($admin, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertForbidden();
    blCall($admin, 'GET', '/api/subscription/payments')->assertOk();
    blCall($admin, 'GET', '/api/subscription/orders')->assertOk();

    blCall($employee, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertForbidden();
    blCall($employee, 'GET', '/api/subscription/payments')->assertForbidden();
    blCall($employee, 'GET', '/api/subscription/orders')->assertForbidden();

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();
});

it('refuses paying from an impersonation session', function () {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $token = impersonationTokenFor($this, User::factory()->role(UserRole::SUPER_ADMIN)->create(), $owner);

    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->postJson("/api/subscription/orders/{$order->id}/pay")
        ->assertForbidden()
        ->assertJsonPath('message', CurrentImpersonation::refusal());
});

it('refuses a super admin own token on the payment routes', function () {
    [, $account] = pyActive();
    $order = pyRenew($account);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    assertSuperAdminRefused(blCall($superAdmin, 'POST', "/api/subscription/orders/{$order->id}/pay"));
    assertSuperAdminRefused(blCall($superAdmin, 'GET', '/api/subscription/payments'));
});

it('keeps one account out of another account payments', function () {
    [$owner, $account] = pyActive();
    [$other, $otherAccount] = pyActive();
    blPay(pyRenew($otherAccount), 'bank-x');

    blCall($owner, 'GET', '/api/subscription/payments')
        ->assertOk()
        ->assertJsonCount(1, 'body.data'); // its own first-period payment only

    blCall($other, 'GET', '/api/subscription/payments')->assertJsonCount(2, 'body.data');
});
