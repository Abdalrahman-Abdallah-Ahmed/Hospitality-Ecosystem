<?php

use App\Enums\CreditEntryKind;
use App\Enums\MeterFeature;
use App\Models\CreditEntry;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US8: a super admin adjusts any account's credits with a reason,
| reads its full ledger, and reconciles it with what was metered.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('adds and removes credits with a reason, recorded with the super admin (US8 independent test)', function () {
    [, $account] = blAccount();
    $super = knSuperAdmin();

    blCall($super, 'POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments", ['credits' => 100, 'reason' => 'Goodwill'])
        ->assertCreated()->assertJsonPath('body.balance', 300);
    blCall($super, 'POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments", ['credits' => -30, 'reason' => 'Correction'])
        ->assertCreated()->assertJsonPath('body.balance', 270);

    $entries = blCall($super, 'GET', "/api/superadmin/accounts/{$account->id}/credits/entries")->assertOk()->json('body.data');
    $added = collect($entries)->firstWhere('kind', 'adjustment_grant');
    $removed = collect($entries)->firstWhere('kind', 'adjustment_debit');

    expect($added['reason'])->toBe('Goodwill')->and($added['actor_id'])->toBe($super->id)
        ->and($removed['credits'])->toBe(-30)->and($removed['actor_id'])->toBe($super->id)
        ->and($entries[0])->toHaveKeys(['rate', 'credit_rate_set_id', 'meter_event_id']);
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.credits_adjusted']);
});

it('never removes credits below zero, and wants a reason and a non-zero amount', function () {
    [, $account] = blAccount();
    $super = knSuperAdmin();

    blCall($super, 'POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments", ['credits' => -201, 'reason' => 'Too much'])
        ->assertStatus(422);
    blCall($super, 'POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments", ['credits' => 0, 'reason' => 'Nothing'])
        ->assertStatus(422);
    blCall($super, 'POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments", ['credits' => 5])
        ->assertStatus(422);

    expect(crAvailable($account))->toBe(200);
});

it('lists accounts by balance, lowest first', function () {
    [, $low] = blAccount();
    [, $high] = blAccount();
    crDrain($low);

    $rows = blCall(knSuperAdmin(), 'GET', '/api/superadmin/credits/accounts?max_balance=0')->assertOk()->json('body.data');

    expect(collect($rows)->pluck('account_id')->all())->toBe([$low->id]);
});

it('lists a meter event without its debit, and confirms the cache matches the ledger (FR-031)', function () {
    crRates(['ai_messages' => 2]);
    [, $account, [$hotel]] = blAccount();
    crMeter($hotel, MeterFeature::AI_MESSAGES, 3);

    $this->partialMock(CreditLedger::class, function ($mock) {
        $mock->shouldReceive('debitFor')->andThrow(new RuntimeException('down'));
    });
    $dropped = crMeter($hotel, MeterFeature::AI_MESSAGES);
    app()->forgetInstance(CreditLedger::class);

    $report = blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/credits/reconciliation?from=".now()->subDay()->toDateString().'&to='.now()->toDateString())
        ->assertOk()->json('body');

    $row = collect($report['by_feature'])->firstWhere('feature_code', 'ai_messages');

    expect($row)->toMatchArray(['metered_quantity' => 4, 'expected_credits' => 8, 'debited_credits' => 6, 'mismatches' => 1])
        ->and($report['mismatches'][0])->toMatchArray(['type' => 'meter_without_debit', 'meter_event_id' => $dropped->id])
        ->and($report['balance']['matches'])->toBeTrue()
        ->and(CreditEntry::query()->where('kind', CreditEntryKind::DEBIT)->count())->toBe(1);
});

it('refuses ranges over 92 days and every hotel token', function () {
    [$owner, $account] = blAccount();

    blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/credits/reconciliation?from=2026-01-01&to=2026-12-01")
        ->assertStatus(422);

    foreach ([
        ['GET', "/api/superadmin/accounts/{$account->id}/credits"],
        ['GET', "/api/superadmin/accounts/{$account->id}/credits/entries"],
        ['POST', "/api/superadmin/accounts/{$account->id}/credits/adjustments"],
        ['GET', "/api/superadmin/accounts/{$account->id}/credits/reconciliation"],
        ['GET', '/api/superadmin/credits/accounts'],
    ] as [$method, $uri]) {
        blCall($owner, $method, $uri, ['credits' => 10, 'reason' => 'x'])->assertForbidden();
    }
});
