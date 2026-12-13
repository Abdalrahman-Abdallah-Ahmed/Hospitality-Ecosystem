<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\AdvisorToolRouterAgent;
use App\Enums\AiAgentName;
use App\Models\AiActivity;
use App\Models\AiUsageLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;

/*
 * Spec 041, FR-013, FR-015 and the credits constraint: the tool groups a turn
 * was given are kept on its AI run entry; the classifier's own call is logged
 * under the Advisor's run; and the turn costs the same credits as before.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
    Queue::fake();
    Embeddings::fake();
});

it('keeps the chosen groups and their reason on the turn\'s run entry', function () {
    $s = aatSeed();
    AdvisorToolRouterAgent::fake([['groups' => ['tasks_maintenance'], 'confidence' => 'high']]);
    AdminAdvisorAgent::fake(['There are two open tasks.']);

    aatChat($this, $s, ['message' => 'What tasks are open?'])->assertOk();

    $run = AiActivity::withoutGlobalScope('hotel')->where('category', 'ai_run')->latest('occurred_at')->first();

    expect($run->usage['tool_choice'])->toBe([
        'groups' => ['core', 'tasks_maintenance'],
        'all' => false,
        'reason' => 'classified',
        'classifier_groups' => ['tasks_maintenance'],
    ]);
});

it('logs the classifier\'s call under the Advisor\'s run', function () {
    $s = aatSeed();
    AdvisorToolRouterAgent::fake([['groups' => ['guests'], 'confidence' => 'high']]);
    AdminAdvisorAgent::fake(['Done.']);

    aatChat($this, $s, ['message' => 'Update Lina\'s phone'])->assertOk();

    $run = AiActivity::withoutGlobalScope('hotel')->where('category', 'ai_run')->latest('occurred_at')->first();
    $classifier = AiUsageLog::withoutGlobalScopes()->where('agent', 'like', '%AdvisorToolRouterAgent')->first();

    expect($classifier)->not->toBeNull()
        ->and($classifier->capability)->toBe(AiAgentName::ADMIN_ADVISOR)
        ->and($classifier->ai_run_id)->toBe($run->ai_run_id);
});

it('charges the same credits for a turn whatever groups it was given', function () {
    crRates(['ai_messages' => 5]);
    [$owner, $account] = blAccount();
    AdminAdvisorAgent::fake(['One.', 'Two.']);

    AdvisorToolRouterAgent::fake([['groups' => [], 'confidence' => 'low']]);
    $before = crAvailable($account);
    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi'])->assertOk();
    $everyTool = $before - crAvailable($account);

    AdvisorToolRouterAgent::fake([['groups' => ['guests'], 'confidence' => 'high']]);
    $before = crAvailable($account);
    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'Hi again'])->assertOk();
    $grouped = $before - crAvailable($account);

    expect($everyTool)->toBeGreaterThan(0)
        ->and($grouped)->toBe($everyTool);
});
