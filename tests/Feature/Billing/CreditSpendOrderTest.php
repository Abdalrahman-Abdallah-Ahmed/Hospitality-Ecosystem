<?php

use App\Enums\CreditEntryKind;
use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US3 / FR-014, FR-014a: plan credits first, then soonest expiry;
| what nothing covers is an overdraft the next grant repays.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function csGrant(string $accountId, CreditGrantSource $source, int $credits, $expiresAt, string $key): CreditGrant
{
    return app(CreditLedger::class)->grant($accountId, $source, $credits, $expiresAt, $key);
}

it('spends plan credits before a top-up (US3 independent test)', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    $subscription = blActivate($account, blPlan('starter', credits: 100));
    $topup = csGrant($account->id, CreditGrantSource::TOPUP, 500, now()->addYear(), 'topup:1');

    crMeter($hotel, MeterFeature::AI_MESSAGES, 120);

    expect(CreditGrant::query()->where('idempotency_key', 'period:'.$subscription->current_period_id)->sole()->remaining)->toBe(0)
        ->and($topup->fresh()->remaining)->toBe(480);
});

it('spends other grants soonest expiry first', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    crDrain($account);
    $late = csGrant($account->id, CreditGrantSource::TOPUP, 10, now()->addMonths(11), 'topup:late');
    $soon = csGrant($account->id, CreditGrantSource::UPGRADE, 10, now()->addMonths(2), 'upgrade:soon');

    crMeter($hotel, MeterFeature::AI_MESSAGES, 12);

    expect($soon->fresh()->remaining)->toBe(0)->and($late->fresh()->remaining)->toBe(8);
});

it('spends the hotel onboarding allowance first, for knowledge work only', function () {
    crRates(['ai_messages' => 1, 'embeddings_generated' => 1]);
    [, $account, [$hotel]] = blAccount();
    $onboarding = CreditGrant::query()->where('hotel_id', $hotel->id)->where('source', CreditGrantSource::ONBOARDING)->sole();

    crMeter($hotel, MeterFeature::EMBEDDINGS_GENERATED, 30);
    crMeter($hotel, MeterFeature::AI_MESSAGES, 5);

    expect($onboarding->fresh()->remaining)->toBe(470)
        ->and(crAvailable($account))->toBe(195);
});

it('overdraws on a running action, and the next grant repays it first (FR-014a)', function () {
    crRates(['ai_messages' => 2]);
    [, $account, [$hotel]] = blAccount();
    crDrain($account);
    csGrant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:one');

    crMeter($hotel, MeterFeature::AI_MESSAGES);   // costs 2 with 1 left

    expect(crAvailable($account))->toBe(-1)
        ->and(CreditBalance::find($account->id)->overdraft)->toBe(1);

    $next = csGrant($account->id, CreditGrantSource::TOPUP, 100, now()->addYear(), 'topup:two');

    expect($next->fresh()->remaining)->toBe(99)
        ->and(CreditEntry::query()->where('kind', CreditEntryKind::REPAYMENT)->sole()->credit_grant_id)->toBe($next->id)
        ->and(crAvailable($account))->toBe(99)
        ->and(app(CreditLedger::class)->rebuildMatches($account->id))->toBeTrue();
});

it('debits two actions finishing together in full', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    crDrain($account);
    csGrant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:one');

    crMeter($hotel, MeterFeature::AI_MESSAGES);
    crMeter($hotel, MeterFeature::AI_MESSAGES);

    expect(crAvailable($account))->toBe(-1);
});

it('never draws from a grant past its expiry, even before the expiry job ran', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    crDrain($account);
    $grant = csGrant($account->id, CreditGrantSource::TOPUP, 50, now()->addDay(), 'topup:short');

    $this->travelTo(now()->addDays(2));
    crMeter($hotel, MeterFeature::AI_MESSAGES);

    expect($grant->fresh()->remaining)->toBe(50)
        ->and(crAvailable($account))->toBe(-1);
});
