<?php

use App\Ai\Agents\InsightsAgent;
use App\Enums\Permission;
use App\Jobs\CreateAiInsightsJob;
use App\Notifications\InsightsReadyNotification;
use App\Services\Metering\MeteringService;
use App\Support\Ai\AiCostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N11: a new set of AI insights, in the inbox of ai_insights.view
| holders, once per generation run.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    AiCostContext::reset();
});

afterEach(function () {
    AiCostContext::reset();
});

it('tells the insights readers once per run, in the inbox only, but not the requester', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $reader = fdEmployee($hotel, [Permission::AI_INSIGHTS_VIEW]);
    $other = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    InsightsAgent::fake([['insights' => [
        ['title' => 'Busy weekend', 'description' => 'Arrivals peak on Friday.', 'category' => 'general', 'source_id' => $hotel->id],
        ['title' => 'Quiet Monday', 'description' => 'Few arrivals.', 'category' => 'general', 'source_id' => $hotel->id],
    ]]]);

    (new CreateAiInsightsJob(['user' => $admin, 'insight_type' => 'general']))->handle(app(MeteringService::class));

    Notification::assertSentToTimes($reader, InsightsReadyNotification::class, 1);
    Notification::assertSentTo($reader, InsightsReadyNotification::class,
        fn ($n, $channels) => $channels === ['database'] && $n->count === 2 && $n->hotelId() === $hotel->id);
    // The admin started the run, so is not told about it (FR-006).
    Notification::assertNotSentTo([$admin, $other], InsightsReadyNotification::class);
});

it('sends nothing when a run produced no insights', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    InsightsAgent::fake([['insights' => []]]);

    (new CreateAiInsightsJob(['user' => $admin, 'insight_type' => 'general']))->handle(app(MeteringService::class));

    Notification::assertNothingSent();
});
