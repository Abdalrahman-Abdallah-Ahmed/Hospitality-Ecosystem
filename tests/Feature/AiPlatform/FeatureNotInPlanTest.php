<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\InsightsAgent;
use App\Jobs\CreateAiInsightsJob;
use App\Jobs\GenerateActivityRecommendationsJob;
use App\Models\AiActivity;
use App\Models\CreditEntry;
use App\Models\HotelGroup;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Laravel\Ai\Embeddings;

/*
| Spec 044, User Story 2 (FR-010, SC-003): an AI feature the plan does not
| include is refused before any model call, spends nothing, and says
| `not_in_plan` so the dashboard can offer an upgrade.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Embeddings::fake();
    Notification::fake();
});

/** Move the account to the Free plan now. */
function fnipToFree(HotelGroup $account): void
{
    app(Subscriptions::class)->moveToFree($account->subscription()->firstOrFail(), 'trial_ended');
}

it('refuses the advisor on Free with 402 not_in_plan, no prompt and no debit', function () {
    blFreePlan();
    [$owner, $account] = blAccount();
    fnipToFree($account);
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'How was last week?'])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'not_in_plan')
        ->assertJsonPath('body.feature', 'admin_advisor')
        ->assertJsonPath('message', __('billing.not_in_plan'));

    AdminAdvisorAgent::assertNeverPrompted();
    expect(AiActivity::withoutGlobalScope('hotel')->latest('id')->first()?->reason)->toBe('not_in_plan')
        ->and(CreditEntry::query()->where('kind', 'debit')->count())->toBe(0);
});

it('refuses insights and recommendation requests up front, queueing nothing', function () {
    blFreePlan();
    [$owner, $account, [$hotel]] = blAccount();
    fnipToFree($account);
    Bus::fake();
    abActivity($hotel);
    $reservation = reservationFor($hotel);

    blCall($owner, 'POST', '/api/ai-insights', [])
        ->assertStatus(402)->assertJsonPath('body.feature', 'insights');
    blCall($owner, 'POST', "/api/reservation/{$reservation->id}/recommendations")
        ->assertStatus(402)->assertJsonPath('body.feature', 'recommendations');

    Bus::assertNotDispatched(CreateAiInsightsJob::class);
    Bus::assertNotDispatched(GenerateActivityRecommendationsJob::class);
});

it('ends a queued insights run on Free without prompting', function () {
    blFreePlan();
    [$owner, $account] = blAccount();
    fnipToFree($account);
    InsightsAgent::fake()->preventStrayPrompts();

    Bus::dispatchSync(new CreateAiInsightsJob(['user' => $owner]));

    InsightsAgent::assertNeverPrompted();
    expect(AiActivity::withoutGlobalScope('hotel')->latest('id')->first()?->reason)->toBe('not_in_plan');
});

it('leaves trial and paid accounts alone, and lets the advisor answer after upgrading', function () {
    blFreePlan();
    $starter = blPlan('starter');
    [$owner, $account] = blAccount();
    AdminAdvisorAgent::fake(['On trial.', 'Upgraded.']);

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertOk()->assertJsonPath('body.reply', 'On trial.');

    fnipToFree($account);
    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertStatus(402);

    $this->travelTo(now()->addHour());
    blActivate($account, $starter);
    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertOk()->assertJsonPath('body.reply', 'Upgraded.');
});
