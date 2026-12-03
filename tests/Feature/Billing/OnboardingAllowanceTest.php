<?php

use App\Enums\CreditGrantSource;
use App\Enums\CreditScope;
use App\Enums\MeterFeature;
use App\Models\CreditGrant;
use App\Models\Hotel;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US7 / D27: every new hotel gets a one-time allowance for its
| knowledge processing, valid 12 months, kept out of the account's balance.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    crRates(['embeddings_generated' => 1, 'ai_messages' => 1]);
});

function oaGrant(Hotel $hotel): CreditGrant
{
    return CreditGrant::query()->where('hotel_id', $hotel->id)->where('source', CreditGrantSource::ONBOARDING)->sole();
}

it('grants a new hotel its allowance for knowledge work, valid 12 months (US7-1)', function () {
    [, $account, [$hotel]] = blAccount();
    $grant = oaGrant($hotel);

    expect($grant->scope)->toBe(CreditScope::KNOWLEDGE)
        ->and($grant->credits)->toBe(500)
        ->and($grant->expires_at->equalTo($hotel->created_at->copy()->addMonths(12)))->toBeTrue()
        ->and(crAvailable($account))->toBe(200);
});

it('spends it on knowledge work only, then the account (US7 independent test, US7-2, US7-3)', function () {
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::EMBEDDINGS_GENERATED, 30);
    expect(oaGrant($hotel)->remaining)->toBe(470)->and(crAvailable($account))->toBe(200);

    crMeter($hotel, MeterFeature::AI_MESSAGES, 10);
    expect(oaGrant($hotel)->remaining)->toBe(470)->and(crAvailable($account))->toBe(190);

    crMeter($hotel, MeterFeature::EMBEDDINGS_GENERATED, 480);
    expect(oaGrant($hotel)->remaining)->toBe(0)->and(crAvailable($account))->toBe(180);
});

it('expires a deleted hotel\'s allowance and gives a new hotel its own (US7-4)', function () {
    [, $account, [$hotel]] = blAccount();
    $hotel->delete();

    $next = Hotel::create(['name' => 'Next', 'slug' => 'next-'.uniqid(), 'currency' => 'EGP', 'hotel_group_id' => $account->id]);

    expect(oaGrant($hotel)->expired_at)->not->toBeNull()
        ->and(oaGrant($next)->remaining)->toBe(500)
        ->and(crAvailable($account))->toBe(200);
});

it('expires the allowance of a hotel moved to another account', function () {
    [, , [$hotel]] = blAccount();
    [, $other] = blAccount();

    $hotel->update(['hotel_group_id' => $other->id]);

    expect(oaGrant($hotel)->expired_at)->not->toBeNull();
});

it('shows each reachable hotel\'s allowance apart from the balance (US7-5)', function () {
    [$owner, , [$a, $b]] = blAccount([5, 5]);

    $onboarding = collect(blCall($owner, 'GET', '/api/credits')->assertOk()->json('body.onboarding'));

    expect($onboarding->pluck('hotel_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all())
        ->and($onboarding->pluck('remaining')->unique()->all())->toBe([500]);
});
