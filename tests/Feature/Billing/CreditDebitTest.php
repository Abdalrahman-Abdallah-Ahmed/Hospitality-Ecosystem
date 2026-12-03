<?php

use App\Enums\CreditEntryKind;
use App\Enums\MeterFeature;
use App\Models\CreditEntry;
use App\Models\MeterEvent;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US1: every cost-driver meter event is debited once, at the
| account's rates.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('debits a guest reply and a recommendation at the trial rates (US1 independent test)', function () {
    crRates(['ai_messages' => 1, 'recommendations_generated' => 2]);
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES);
    crMeter($hotel, MeterFeature::RECOMMENDATIONS_GENERATED);

    // The hotel's onboarding allowance is a separate, knowledge-only grant.
    $entries = CreditEntry::query()->where('hotel_group_id', $account->id)
        ->whereHas('grant', fn ($grant) => $grant->where('scope', 'account'))
        ->get();

    expect(crAvailable($account))->toBe(197)
        ->and($entries)->toHaveCount(3)
        ->and($entries->sum('credits'))->toBe(197);
});

it('records what each debit was (FR-015)', function () {
    $set = crRates(['recommendations_generated' => 2]);
    [, $account, [$hotel]] = blAccount();

    $event = crMeter($hotel, MeterFeature::RECOMMENDATIONS_GENERATED, 3);

    $debit = CreditEntry::query()->where('kind', CreditEntryKind::DEBIT)->sole();

    expect($debit->credits)->toBe(-6)
        ->and($debit->meter_event_id)->toBe($event->id)
        ->and($debit->feature_code)->toBe('recommendations_generated')
        ->and($debit->quantity)->toBe(3)
        ->and($debit->rate)->toBe(2)
        ->and($debit->credit_rate_set_id)->toBe($set->id)
        ->and($debit->hotel_id)->toBe($hotel->id);
});

it('debits a replayed meter event once (FR-013)', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES, key: 'whatsapp-inbound:1');
    crMeter($hotel, MeterFeature::AI_MESSAGES, key: 'whatsapp-inbound:1');

    expect(crAvailable($account))->toBe(199);
});

it('takes nothing for a zero rate, a value signal or an unpriced action', function () {
    crRates(['ai_messages' => 0]);
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES);
    crMeter($hotel, MeterFeature::BOOKINGS_CREATED);
    crMeter($hotel, MeterFeature::AI_INSIGHTS_GENERATED);

    expect(CreditEntry::query()->where('kind', CreditEntryKind::DEBIT)->count())->toBe(0)
        ->and(crAvailable($account))->toBe(200);
});

it('debits a hotel-started WhatsApp message at the outbound rate', function () {
    crRates(['whatsapp_outbound' => 3]);
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::PROACTIVE_MESSAGES_SENT);

    expect(crAvailable($account))->toBe(197);
});

it('debits at the subscription snapshot, not a newer published set (FR-012)', function () {
    [, $account, [$hotel]] = blAccount();
    blActivate($account, blPlan('starter', credits: 1000)); // snapshot: ai_messages 1

    crRates(['ai_messages' => 50]);
    crMeter($hotel, MeterFeature::AI_MESSAGES);

    expect(crAvailable($account))->toBe(999);
});

it('keeps the meter event when the debit fails', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();

    $this->partialMock(CreditLedger::class)->shouldReceive('debitFor')->andThrow(new RuntimeException('ledger down'));

    $event = crMeter($hotel, MeterFeature::AI_MESSAGES);

    expect($event)->not->toBeNull()
        ->and(MeterEvent::query()->whereKey($event->id)->exists())->toBeTrue()
        ->and(CreditEntry::query()->where('kind', CreditEntryKind::DEBIT)->count())->toBe(0);
});
