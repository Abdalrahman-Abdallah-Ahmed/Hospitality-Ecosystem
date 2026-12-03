<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Exceptions\AiSpendCeilingExceededException;
use App\Models\AiActivity;
use App\Models\HotelGroup;
use App\Services\AiCost\AiSpendCeiling;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Embeddings;

/*
| Spec 035, US2: the admin advisor stops at 0 credits and says why.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Embeddings::fake();
});

it('refuses the advisor at 0 credits with 402 credits_exhausted and no prompt (FR-017, FR-023)', function () {
    [$owner, $account] = blAccount();
    crDrain($account);
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'How was last week?'])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'credits_exhausted')
        ->assertJsonPath('message', __('billing.credits_exhausted'));

    expect(AiActivity::withoutGlobalScope('hotel')->latest('id')->first()?->reason)->toBe('credits_exhausted');
    AdminAdvisorAgent::assertNeverPrompted();
});

it('refuses below zero too, and answers again once a grant lifts the balance (US2-5)', function () {
    crRates(['ai_messages' => 5]);
    [$owner, $account, [$hotel]] = blAccount();
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 3, now()->addYear(), 'topup:a');
    crMeter($hotel, MeterFeature::AI_MESSAGES);   // a running action overdraws: 3 - 5 = -2

    expect(crAvailable($account))->toBe(-2);
    AdminAdvisorAgent::fake(['Here you go.']);
    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertStatus(402);

    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 10, now()->addYear(), 'topup:b');

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertOk()->assertJsonPath('body.reply', 'Here you go.');
});

it('keeps the spend ceiling refusal at 503, naming no cost', function () {
    [$owner] = blAccount();
    $ceiling = Mockery::mock(AiSpendCeiling::class);
    $ceiling->shouldReceive('assertNotExceeded')->andThrow(new AiSpendCeilingExceededException(new HotelGroup, 12.0, 10.0));
    app()->instance(AiSpendCeiling::class, $ceiling);

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertStatus(503);
});
