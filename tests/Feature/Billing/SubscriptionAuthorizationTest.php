<?php

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034: who sees and changes a subscription (FR-017, FR-018, FR-029a,
| FR-032, analysis C1).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

const SA_ROUTES = [
    ['GET', '/api/subscription'],
    ['GET', '/api/plans'],
    ['GET', '/api/subscription/orders'],
    ['POST', '/api/subscription/plan'],
    ['POST', '/api/subscription/cancel'],
    ['POST', '/api/subscription/resume'],
    ['DELETE', '/api/subscription/scheduled-change'],
];

it('lets another admin view but not change the plan (US2-4)', function () {
    [, , [$hotel]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);

    blCall($admin, 'GET', '/api/subscription')->assertOk();
    blCall($admin, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('starter')->plan_id])->assertForbidden();
});

it('refuses an admin who reaches only some hotels of the account (US2-4a)', function () {
    [, , [$first]] = blAccount([1, 1]);
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $first->id]);

    blCall($admin, 'GET', '/api/subscription')->assertForbidden();
    blCall($admin, 'GET', '/api/subscription/orders')->assertForbidden();
});

it('refuses employees on every billing route whatever their role grants (US2-5)', function (string $method, string $uri) {
    [, , [$hotel]] = blAccount();
    $role = StaffRole::create(['hotel_id' => $hotel->id, 'name' => 'Everything', 'permissions' => array_map(fn ($p) => $p->value, Permission::cases())]);
    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id, 'staff_role_id' => $role->id]);

    blCall($employee, $method, $uri, ['plan_id' => (string) Str::uuid()])->assertForbidden();
})->with(SA_ROUTES);

it('refuses a plan change during an impersonation session (US7-6)', function () {
    [$owner] = blAccount();
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    $token = $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/superadmin/users/{$owner->id}/impersonate")
        ->assertSuccessful()
        ->json('body.token');

    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->postJson('/api/subscription/plan', ['plan_id' => blPlan('starter')->plan_id])
        ->assertForbidden();
});

it('never shows credit rates, cost or exchange rates to a hotel (FR-029a)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));

    $json = json_encode([
        blCall($owner, 'GET', '/api/subscription')->json('body'),
        blCall($owner, 'GET', '/api/plans')->json('body'),
        blCall($owner, 'GET', '/api/subscription/orders')->json('body'),
    ]);

    expect($json)->not->toContain('credit_rates')
        ->not->toContain('cost_usd')
        ->not->toContain('usd_per_unit')
        ->not->toContain('exchange_rate');
});

it('keeps one account out of another account orders (FR-032)', function () {
    [, $accountA] = blAccount();
    [$ownerB] = blAccount();
    blActivate($accountA, blPlan('starter'));
    $orderA = $accountA->subscription->fresh()->currentPeriod->order_id;

    blCall($ownerB, 'GET', "/api/subscription/orders/{$orderA}")->assertNotFound();
    expect(blCall($ownerB, 'GET', '/api/subscription/orders')->json('body.data'))->toBe([]);
});
