<?php

use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Models\CreditBalance;
use App\Models\CreditGrant;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, FR-003 / SC-001: the balance can be rebuilt from the ledger alone.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('rebuilds every cache from the entries after grants, debits, an overdraft, a repayment and an expiry', function () {
    crRates(['ai_messages' => 1, 'recommendations_generated' => 2]);
    [, $account, [$hotel]] = blAccount();
    $ledger = app(CreditLedger::class);

    crMeter($hotel, MeterFeature::AI_MESSAGES, 150);
    crMeter($hotel, MeterFeature::RECOMMENDATIONS_GENERATED, 30);   // 60 of 50 left: overdraft 10
    $ledger->grant($account->id, CreditGrantSource::TOPUP, 100, now()->addYear(), 'topup:test');   // repays 10
    $ledger->expire(CreditGrant::query()->where('source', CreditGrantSource::TOPUP)->sole());
    crMeter($hotel, MeterFeature::AI_MESSAGES, 4);

    $rebuilt = $ledger->rebuild($account->id);

    expect($rebuilt['balance'])->toBe(-4)
        ->and($rebuilt['overdraft'])->toBe(4)
        ->and(CreditBalance::find($account->id)->balance)->toBe(-4)
        ->and($ledger->rebuildMatches($account->id))->toBeTrue();
});
