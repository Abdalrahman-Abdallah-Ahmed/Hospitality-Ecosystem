<?php

use App\Enums\MeterFeature;
use App\Models\User;
use App\Notifications\CreditThresholdNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 039, FR-048: the owner chooses at which levels of the period's
| credits used they are told (quickstart Q16).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    config(['billing.trial_credit_allowance' => 100]);
    crRates(['ai_messages' => 1]);
    Notification::fake();
});

function calSent(User $owner, int $threshold): int
{
    return Notification::sent($owner, CreditThresholdNotification::class)->filter(fn ($n) => $n->threshold === $threshold)->count();
}

it('tells the owner at each chosen level, once, instead of at 80 %', function () {
    [$owner, , [$hotel]] = blAccount();
    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['alert_levels' => [50, 90]]])
        ->assertOk();

    crMeter($hotel, MeterFeature::AI_MESSAGES, 50);
    crMeter($hotel, MeterFeature::AI_MESSAGES, 10);
    crMeter($hotel, MeterFeature::AI_MESSAGES, 25);

    expect(calSent($owner, 50))->toBe(1)
        ->and(calSent($owner, 80))->toBe(0)
        ->and(calSent($owner, 90))->toBe(0);

    crMeter($hotel, MeterFeature::AI_MESSAGES, 5);

    expect(calSent($owner, 90))->toBe(1);
    Notification::assertSentTo($owner, CreditThresholdNotification::class, fn ($n, $channels) => $n->threshold === 50
        && $n->toArray($owner)['title'] === __('billing.credits_threshold_title', ['percent' => 50]));
});

it('keeps 80 % when the owner chose no level', function () {
    [$owner, , [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES, 80);

    expect(calSent($owner, 80))->toBe(1);
});

it('refuses levels outside 1 to 99, or more than three', function (array $levels) {
    [$owner] = blAccount();

    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['alert_levels' => $levels]])
        ->assertUnprocessable();
})->with([
    'zero' => [[0]],
    'hundred' => [[100]],
    'four levels' => [[10, 20, 30, 40]],
    'repeated' => [[50, 50]],
]);
