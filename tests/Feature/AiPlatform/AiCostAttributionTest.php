<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\AiAgentName;
use App\Enums\AiOperation;
use App\Enums\AiTriggerKind;
use App\Enums\InboundMessageStatus;
use App\Enums\KnowledgeBaseCategory;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Exceptions\AiSpendCeilingExceededException;
use App\Jobs\AiCost\FlagAiCostOverrunsJob;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Jobs\SyncKnowledgeChunksJob;
use App\Models\AiUsageLog;
use App\Models\ExchangeRate;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\KnowledgeBaseArticle;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Notifications\PlatformAlertNotification;
use App\Services\AiCost\AiCostRecorder;
use App\Services\Billing\SubscriptionRevenue;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use App\Support\Ai\AiCostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Embeddings;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    config(['ai_cost.daily_ceiling_usd' => 50.00]);
    config(['ai_cost.alert_margin_threshold' => 0.50]);

    AiCostContext::reset();

    // The app's default text model, priced so the arithmetic in these tests
    // is checkable by hand: $1 per million in, $10 per million out.
    priceAiModels(['openai:gpt-5.4' => costTestRates()]);
});

afterEach(function () {
    AiCostContext::reset();
});

function costHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function costHotel(string $name = 'Cost Hotel'): Hotel
{
    return Hotel::create([
        'name' => $name,
        'slug' => 'cost-'.uniqid(),
        'currency' => 'EUR',
    ]);
}

/**
 * @return array<string, string>
 */
function costTestRates(): array
{
    return [
        'input_tokens' => '1.00',
        'output_tokens' => '10.00',
        'cached_input_tokens' => '0.10',
        'cache_write_input_tokens' => '1.25',
    ];
}

function recorder(): AiCostRecorder
{
    return app(AiCostRecorder::class);
}

/**
 * Log one call as though a provider had just answered.
 */
function logCall(Hotel $hotel, AiTriggerKind $kind, array $attributes = []): AiUsageLog
{
    return AiCostContext::for(
        kind: $kind,
        hotel: $hotel,
        callback: fn () => recorder()->record(...array_merge([
            'agent' => 'GuestConciergeAgent',
            'provider' => 'openai',
            'model' => 'gpt-5.4',
            'operation' => AiOperation::CHAT,
            'inputTokens' => 1_000_000,
            'outputTokens' => 0,
        ], $attributes)),
    );
}

it('logs cost for every agent call including failures and retries', function () {
    $hotel = costHotel();
    $guest = Guest::create([
        'hotel_id' => $hotel->id,
        'first_name' => 'Ada',
        'last_name' => 'Byron',
        'phone' => '+201000000001',
    ]);

    GuestConciergeAgent::fake(['Of course, happy to help!']);

    $this->mock(WhatsAppMessageService::class, function ($mock) {
        $mock->shouldReceive('send')->andReturn(true);
    });

    (new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create([
            'phone_number' => '+201000000001',
            'status' => InboundMessageStatus::RECEIVED,
        ]),
        phoneNumber: '+201000000001',
        messageText: 'What time is breakfast?',
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $hotel,
        reservation: null,
        devicePaired: true,
    ))->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    // The agent call was logged without the job, the agent, or the tools
    // being told to log anything: capture is central.
    $log = AiUsageLog::where('operation', AiOperation::CHAT->value)->first();

    expect($log)->not->toBeNull()
        ->and($log->agent)->toBe('GuestConciergeAgent')
        ->and($log->hotel_group_id)->toBe($hotel->hotel_group_id)
        ->and($log->trigger_kind)->toBe(AiTriggerKind::GUEST_MESSAGE)
        ->and($log->succeeded)->toBeTrue()
        ->and($log->attempt)->toBe(1);

    // A retry is a second row, not an overwrite of the first: the retry cost
    // real money and a total that hides it understates the bill.
    $hotelForRetry = costHotel('Retry Hotel');

    AiCostContext::for(
        kind: AiTriggerKind::STAFF_REQUEST,
        hotel: $hotelForRetry,
        callback: function () {
            AiCostContext::nextAttempt();
            recorder()->record(
                agent: 'AdminAdvisorAgent', provider: 'openai', model: 'gpt-5.4',
                operation: AiOperation::CHAT, succeeded: false, failureReason: 'RateLimited',
            );

            AiCostContext::nextAttempt();
            recorder()->record(
                agent: 'AdminAdvisorAgent', provider: 'openai', model: 'gpt-5.4',
                operation: AiOperation::CHAT, inputTokens: 500_000,
            );
        },
    );

    $attempts = AiUsageLog::where('hotel_group_id', $hotelForRetry->hotel_group_id)
        ->orderBy('attempt')->get();

    expect($attempts)->toHaveCount(2)
        ->and($attempts[0]->succeeded)->toBeFalse()
        ->and($attempts[0]->attempt)->toBe(1)
        ->and($attempts[0]->failure_reason)->toBe('RateLimited')
        ->and($attempts[1]->succeeded)->toBeTrue()
        ->and($attempts[1]->attempt)->toBe(2);
});

it('prices every call from config/ai-pricing.php and keeps the cost it was logged at', function () {
    $hotel = costHotel();

    $before = logCall($hotel, AiTriggerKind::STAFF_REQUEST);

    // The model gets more expensive: $4 per million in.
    priceAiModels(['openai:gpt-5.4' => [...costTestRates(), 'input_tokens' => '4.00']]);

    $after = logCall($hotel, AiTriggerKind::STAFF_REQUEST);

    // Cost is computed and stored when the call is made, so a later price
    // change never rewrites what an earlier call cost.
    expect((float) $before->cost_usd)->toBe(1.0)
        ->and((float) $before->fresh()->cost_usd)->toBe(1.0)
        ->and((float) $after->cost_usd)->toBe(4.0)
        ->and($after->cost_is_estimated)->toBeFalse();
});

it('attributes a guest-triggered call to the right hotel group', function () {
    $ours = costHotel('Ours');
    $theirs = costHotel('Theirs');

    logCall($ours, AiTriggerKind::GUEST_MESSAGE);

    $log = AiUsageLog::first();

    expect($log->hotel_group_id)->toBe($ours->hotel_group_id)
        ->and($log->hotel_id)->toBe($ours->id)
        ->and($log->hotel_group_id)->not->toBe($theirs->hotel_group_id);
});

it('marks estimated costs and reports the estimated percentage', function () {
    $hotel = costHotel();
    $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    // One priced call, and one on a model nobody has priced.
    logCall($hotel, AiTriggerKind::STAFF_REQUEST);
    $unpriced = logCall($hotel, AiTriggerKind::STAFF_REQUEST, ['model' => 'gpt-nobody-priced']);

    expect($unpriced->cost_is_estimated)->toBeTrue()
        ->and((float) $unpriced->cost_usd)->toBe(0.0);

    $response = $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/superadmin/ai-cost')
        ->assertStatus(200);

    $account = collect($response->json('body.accounts'))
        ->firstWhere('hotel_group_id', $hotel->hotel_group_id);

    // Half the rows are estimated, and the total says so rather than
    // presenting itself as measured.
    expect($account['cost_basis'])->toBe('mixed')
        ->and($account['estimated_rows_pct'])->toEqual(50.0);

    // A zero that means "not priced" is named, so it is never read as free.
    expect($response->json('body.unpriced_models'))->toHaveCount(1)
        ->and($response->json('body.unpriced_models.0.model'))->toBe('openai/gpt-nobody-priced');
});

it('separates cost by trigger kind', function () {
    $hotel = costHotel();
    $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    // 1.00 USD each.
    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 1_000_000]);
    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 1_000_000]);
    logCall($hotel, AiTriggerKind::STAFF_REQUEST, ['inputTokens' => 1_000_000]);
    logCall($hotel, AiTriggerKind::SCHEDULED_JOB, ['inputTokens' => 1_000_000]);

    $response = $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/superadmin/ai-cost')
        ->assertStatus(200);

    $account = collect($response->json('body.accounts'))
        ->firstWhere('hotel_group_id', $hotel->hotel_group_id);

    // The split that matters: guest-driven spend is the half nothing we
    // decide bounds.
    expect($account['by_trigger']['guest_message'])->toEqual(2.0)
        ->and($account['by_trigger']['staff_request'])->toEqual(1.0)
        ->and($account['by_trigger']['scheduled_job'])->toEqual(1.0)
        ->and($account['by_trigger']['unattributed'])->toEqual(0.0);
});

it('reads margin from subscription orders, and returns null where there is no revenue (spec 034, US8)', function () {
    $paying = costHotel('Paying');
    $unknown = costHotel('Unknown');
    $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    ExchangeRate::create(['currency' => 'EGP', 'usd_per_unit' => '0.02', 'effective_from' => now()->subYear()->toDateString()]);
    blActivate($paying->hotelGroup, blPlan('margin', 5_210_000));

    // 100 USD of cost each.
    logCall($paying, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 100_000_000]);
    logCall($unknown, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 100_000_000]);

    // The order's service starts now; ask for a range that covers it.
    $from = now()->toDateString();
    $to = now()->addDays(10)->toDateString();
    $response = $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->getJson("/api/superadmin/ai-cost?from={$from}&to={$to}")
        ->assertStatus(200);

    $accounts = collect($response->json('body.accounts'));
    $row = $accounts->firstWhere('hotel_group_id', $paying->hotel_group_id);
    $expected = app(SubscriptionRevenue::class)->forRange($paying->hotelGroup, now()->startOfDay(), now()->addDays(10)->endOfDay());

    expect($row['revenue'])->toMatchArray(['currency' => 'EGP', 'net_of_vat' => true])
        ->and($row['exchange_rate']['usd_per_unit'])->toBe('0.02000000')
        ->and($row['revenue_usd'])->toBeGreaterThan(0)
        ->and($row['gross_margin'])->toEqual(round($row['revenue_usd'] - 100, 2))
        ->and($row['margin_basis'])->toBe('subscription orders, apportioned by time')
        ->and($row)->not->toHaveKey('contract_value')
        ->and($expected['amount_minor'])->toBeGreaterThan(0);

    // Null, not zero, and with the reason attached.
    $none = $accounts->firstWhere('hotel_group_id', $unknown->hotel_group_id);
    expect($none['gross_margin'])->toBeNull()
        ->and($none['margin_unavailable_reason'])->toContain('No order');

    expect($response->json('body.currency'))->toBe('USD');
});

it('returns a null margin when an order currency has no exchange rate', function () {
    $hotel = costHotel('NoRate');
    blActivate($hotel->hotelGroup, blPlan('gbp', 100_000, currency: 'GBP'));

    expect(app(SubscriptionRevenue::class)->forRange($hotel->hotelGroup, now()->startOfMonth(), now()->addDay()))
        ->usd->toBeNull()
        ->reason->toContain('No exchange rate for GBP');
});

it('does not lose the AI response when cost logging fails', function () {
    [$admin, $hotel] = (function () {
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $hotel = Hotel::create([
            'name' => 'Advisor Hotel',
            'slug' => 'advisor-'.$admin->id,
            'currency' => 'EUR',
        ]);
        $admin->update(['hotel_id' => $hotel->id]);

        return [$admin->fresh(), $hotel];
    })();

    AdminAdvisorAgent::fake(['Here is some advice about your hotel.']);

    // The cost write itself is broken. safely() is left real, because it is
    // the thing under test: the guarantee is that it absorbs this.
    $this->partialMock(AiCostRecorder::class, function ($mock) {
        $mock->shouldReceive('record')->andThrow(new RuntimeException('cost logging is down'));
    });

    // The advisor still answers. A lost cost row is a line in a report; a
    // lost answer is a customer.
    $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'How are we doing?'])
        ->assertStatus(200)
        ->assertJsonPath('body.reply', 'Here is some advice about your hotel.');

    expect(AiUsageLog::count())->toBe(0);
});

it('logs embeddings from the knowledge base sync', function () {
    $hotel = costHotel();

    priceAiModels([
        'openai:gpt-5.4' => costTestRates(),
        'openai:text-embedding-3-small' => ['input_tokens' => '0.02'],
    ]);

    Embeddings::fake();

    $article = KnowledgeBaseArticle::withoutEvents(fn () => KnowledgeBaseArticle::create([
        'hotel_id' => $hotel->id,
        'title' => 'Breakfast times',
        'content' => str_repeat('Breakfast is served from 7am to 10:30am in the main restaurant. ', 20),
        'category' => KnowledgeBaseCategory::HOSPITALITY_BEST_PRACTICES->value,
        // Only a published article is synced; a draft is never put into search.
        'status' => 'published',
    ]));

    (new SyncKnowledgeChunksJob($article))->handle(app(MeteringService::class));

    $log = AiUsageLog::where('operation', AiOperation::EMBEDDING->value)->first();

    // Pure cost with no visible output, and the line everyone forgets.
    expect($log)->not->toBeNull()
        ->and($log->hotel_group_id)->toBe($hotel->hotel_group_id)
        ->and($log->trigger_kind)->toBe(AiTriggerKind::SCHEDULED_JOB)
        ->and($log->trigger_type)->toBe($article->getMorphClass())
        ->and($log->trigger_id)->toBe($article->id);
});

it('attributes an embedding made inside a guest conversation to that guest', function () {
    $hotel = costHotel();

    Embeddings::fake();

    // A knowledge-base search inside a conversation is guest-driven cost,
    // even though the embedding call itself knows nothing about guests.
    AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $hotel,
        callback: fn () => Embeddings::for(['what time is breakfast'])->dimensions(1536)->generate(),
    );

    $log = AiUsageLog::where('operation', AiOperation::EMBEDDING->value)->first();

    expect($log)->not->toBeNull()
        ->and($log->trigger_kind)->toBe(AiTriggerKind::GUEST_MESSAGE)
        ->and($log->hotel_group_id)->toBe($hotel->hotel_group_id);
});

it('records an undeclared call as unattributed rather than guessing its trigger', function () {
    Embeddings::fake();

    // No context at all, and no tenant scope to fall back on.
    Embeddings::for(['an orphaned call'])->dimensions(1536)->generate();

    $log = AiUsageLog::first();

    // Still logged — that is the point of central capture — but filed
    // honestly rather than assigned to whichever kind looked likely.
    expect($log)->not->toBeNull()
        ->and($log->trigger_kind)->toBe(AiTriggerKind::UNATTRIBUTED)
        ->and($log->hotel_group_id)->toBeNull();
});

it('stops an account that has passed its hard daily ceiling', function () {
    $hotel = costHotel();

    config(['ai_cost.daily_ceiling_usd' => 10.00]);

    // $12 spent today, past the $10 ceiling.
    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 12_000_000]);

    expect(fn () => AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $hotel,
        callback: fn () => 'should not run',
    ))->toThrow(AiSpendCeilingExceededException::class);

    // A different account is untouched: the ceiling bounds one account, not
    // the system.
    $other = costHotel('Untouched');

    expect(AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $other,
        callback: fn () => 'ran fine',
    ))->toBe('ran fine');
});

it('stops guest-driven spend at its share of the ceiling while staff work continues', function () {
    $hotel = costHotel();

    config([
        'ai_cost.daily_ceiling_usd' => 10.00,
        'ai_cost.guest_share_of_daily_ceiling' => 0.60,
    ]);

    // $6 of guest traffic: under the $10 account ceiling, at the $6 guest share.
    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 6_000_000]);

    expect(fn () => AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $hotel,
        callback: fn () => 'should not run',
    ))->toThrow(AiSpendCeilingExceededException::class);

    expect(AiCostContext::for(
        kind: AiTriggerKind::STAFF_REQUEST,
        hotel: $hotel,
        callback: fn () => 'staff still served',
    ))->toBe('staff still served');
});

it('alerts on a thin margin without throttling anything', function () {
    $hotel = costHotel();
    $other = costHotel('NoPlan');

    // Deliberately out of the way: this test is about the alert, and the
    // abuse stop is a different mechanism with a different purpose.
    config(['ai_cost.daily_ceiling_usd' => 1000.00]);
    ExchangeRate::create(['currency' => 'EGP', 'usd_per_unit' => '0.02', 'effective_from' => now()->subYear()->toDateString()]);
    blActivate($hotel->hotelGroup, blPlan('thin', 100_000));

    // 60 USD of cost against a few dollars of month-to-date revenue.
    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 60_000_000]);
    logCall($other, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 60_000_000]);

    $this->travel(1)->hours();
    $flagged = (new FlagAiCostOverrunsJob)->handle();

    expect($flagged)->toHaveCount(1)
        ->and($flagged[0]['hotel_group_id'])->toBe($hotel->hotel_group_id)
        ->and($flagged[0]['month_to_date_cost_usd'])->toBe(60.0)
        ->and($flagged[0]['month_to_date_revenue_usd'])->toBeGreaterThan(0)
        ->and($flagged[0]['basis'])->toBe('subscription orders, apportioned by time')
        ->and($flagged[0]['action'])->toContain('Alert only');

    // Alerting must not have limited the account: the next call still runs.
    expect(AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $hotel,
        callback: fn () => 'still served',
    ))->toBe('still served');
});

it('prices cached input separately from fresh input', function () {
    $hotel = costHotel();

    // 1M fresh at $1, 1M cached at $0.10, 1M out at $10.
    $log = logCall($hotel, AiTriggerKind::STAFF_REQUEST, [
        'inputTokens' => 1_000_000,
        'cachedTokens' => 1_000_000,
        'outputTokens' => 1_000_000,
    ]);

    // Cached tokens are not included in input_tokens by the AI package, so
    // charging both at the full input rate would overstate the bill.
    expect((float) $log->cost_usd)->toBe(11.1)
        ->and($log->cost_is_estimated)->toBeFalse();
});

it('keeps ai usage logs append-only', function () {
    $hotel = costHotel();
    $log = logCall($hotel, AiTriggerKind::STAFF_REQUEST);

    expect(fn () => $log->update(['cost_usd' => 0]))->toThrow(RuntimeException::class)
        ->and(fn () => $log->delete())->toThrow(RuntimeException::class);
});

it('stores cost in usd only, converting at read time', function () {
    // The schema holds what the provider charged, in the currency it charged
    // it. A converted figure written at write time would bake one day's rate
    // into a permanent row and make history unreproducible.
    expect(Schema::hasColumn('ai_usage_logs', 'cost_usd'))->toBeTrue()
        ->and(Schema::hasColumn('ai_usage_logs', 'cost_eur'))->toBeFalse()
        ->and(Schema::hasColumn('ai_usage_logs', 'fx_rate'))->toBeFalse();

    // Six decimals, because a single call may cost $0.000420 and two
    // decimals would round the entire cost base to zero.
    $hotel = costHotel();
    $log = logCall($hotel, AiTriggerKind::STAFF_REQUEST, ['inputTokens' => 420]);

    expect((float) $log->cost_usd)->toBe(0.00042);
});

it('reports a cost of fractions of a cent instead of rounding it away', function () {
    $hotel = costHotel();
    $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    // A real month for a small account: twelve calls totalling well under a
    // cent. Rounding money to cents at read time would report this hotel as
    // costing nothing to serve, which is never true of a hotel that made
    // calls — the same mistake decimal(12,6) exists to prevent at write time.
    foreach (range(1, 12) as $ignored) {
        logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 109]);
    }

    $response = $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/superadmin/ai-cost')
        ->assertStatus(200);

    $account = collect($response->json('body.accounts'))
        ->firstWhere('hotel_group_id', $hotel->hotel_group_id);

    // 12 x 109 tokens at $1/M = $0.001308, or $0.000109 a call.
    expect($account['calls'])->toBe(12)
        ->and($account['ai_cost_usd'])->toEqual(0.001308)
        ->and($account['by_trigger']['guest_message'])->toEqual(0.001308)
        ->and($account['cost_per_call_usd'])->toEqual(0.000109);
});

it('blocks a non super admin from the ai cost report', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = costHotel();
    $admin->update(['hotel_id' => $hotel->id]);

    // The cost report reads every account, and cost_usd is our own cost of
    // goods. A hotel admin reaching it would see both other customers' usage
    // and our margin on their own contract.
    $this->withHeaders(costHeaders())->actingAs($admin->fresh(), 'sanctum')
        ->getJson('/api/superadmin/ai-cost')
        ->assertStatus(403);
});

it('keeps the split-out admin routes behind the full middleware stack', function () {
    // routes/superadmin.php is registered in bootstrap/app.php rather than nested
    // inside routes/api.php. This asserts the move did not quietly drop a
    // layer — the failure mode of that refactor is a route that still answers
    // but no longer checks who is asking.
    // The aliases as declared, in order. Their resolution to real classes is
    // covered by the 403 tests either side of this one.
    $expected = ['api', 'api.key', 'auth:sanctum', 'throttle:api', 'tenant', 'super_admin'];

    foreach (['api/superadmin/usage', 'api/superadmin/ai-cost'] as $uri) {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === $uri);

        expect($route)->not->toBeNull("route {$uri} is missing")
            ->and($route->gatherMiddleware())->toBe($expected);
    }
});

it('bills cache writes at their own rate', function () {
    // 1M fresh at $1 plus 1M written to the cache at $1.25.
    $log = logCall(costHotel(), AiTriggerKind::STAFF_REQUEST, [
        'inputTokens' => 1_000_000,
        'cacheWriteTokens' => 1_000_000,
    ]);

    // The log still counts the written tokens as input the model read.
    expect((float) $log->cost_usd)->toBe(2.25)
        ->and($log->input_tokens)->toBe(2_000_000)
        ->and($log->cost_is_estimated)->toBeFalse();
});

it('bills gemini thinking tokens as output, since gemini reports them outside the completion count', function () {
    priceAiModels(['gemini:gemini-2.5-flash' => ['input_tokens' => '1.00', 'output_tokens' => '10.00']]);

    // laravel/ai's Gemini driver reports candidatesTokenCount as completion
    // and thoughtsTokenCount as reasoning, separately. Both are billed, and
    // the row stores the output that was billed, so its tokens match its cost.
    $log = logCall(costHotel(), AiTriggerKind::GUEST_MESSAGE, [
        'provider' => 'gemini',
        'model' => 'gemini-2.5-flash',
        'inputTokens' => 0,
        'outputTokens' => 100_000,
        'reasoningTokens' => 100_000,
    ]);

    expect((float) $log->cost_usd)->toBe(2.0)
        ->and($log->output_tokens)->toBe(200_000)
        ->and($log->cost_is_estimated)->toBeFalse();
});

it('does not count cached input twice for a driver whose prompt count includes the cache', function () {
    priceAiModels(['mistral:mistral-small-2603' => costTestRates()]);

    // Mistral's promptTokens is the provider's raw, cache-inclusive count:
    // 1M prompt of which 400k came from the cache.
    $log = logCall(costHotel(), AiTriggerKind::STAFF_REQUEST, [
        'provider' => 'mistral',
        'model' => 'mistral-small-2603',
        'inputTokens' => 1_000_000,
        'cachedTokens' => 400_000,
    ]);

    // 600k fresh at $1 plus 400k cached at $0.10.
    expect((float) $log->cost_usd)->toBe(0.64)
        ->and($log->input_tokens)->toBe(600_000)
        ->and($log->cached_tokens)->toBe(400_000);
});

it('prices a model whose introductory rate ends at the rate in effect on the day of the call', function () {
    // gemini-3.7-flash is a retired ID Google routes to 3.8 Flash, whose
    // rates double from 2027-01-01. 1M in at 0.75 / 1.50, 1M out at 3.75 / 7.50.
    $call = fn (string $at) => logCall(costHotel(), AiTriggerKind::GUEST_MESSAGE, [
        'provider' => 'gemini',
        'model' => 'gemini-3.7-flash',
        'inputTokens' => 1_000_000,
        'outputTokens' => 1_000_000,
        'occurredAt' => Carbon::parse($at),
    ]);

    $before = $call('2026-12-31 23:00:00');
    $after = $call('2027-01-05 09:00:00');

    expect((float) $before->cost_usd)->toBe(4.5)
        ->and($before->cost_is_estimated)->toBeFalse()
        ->and((float) $after->cost_usd)->toBe(9.0)
        ->and($after->cost_is_estimated)->toBeFalse();
});

it('records a rerank at zero without calling it an unpriced model', function () {
    $hotel = costHotel();
    $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    Log::spy();

    $log = logCall($hotel, AiTriggerKind::GUEST_MESSAGE, [
        'agent' => 'Reranking',
        'provider' => 'cohere',
        'model' => 'rerank-v3.5',
        'operation' => AiOperation::RERANK,
        'inputTokens' => 0,
    ]);

    // Billed per search, which no event reports: zero, exact, and quiet.
    expect((float) $log->cost_usd)->toBe(0.0)
        ->and($log->cost_is_estimated)->toBeFalse();
    Log::shouldNotHaveReceived('warning');

    $this->withHeaders(costHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/superadmin/ai-cost')
        ->assertOk()
        ->assertJsonPath('body.unpriced_models', []);
});

it('records a failed-over attempt as an estimate of zero without pricing it', function () {
    Log::spy();

    $log = logCall(costHotel(), AiTriggerKind::GUEST_MESSAGE, [
        'inputTokens' => 0,
        'succeeded' => false,
        'failureReason' => 'RateLimited: slow down',
    ]);

    // The provider may have billed something, but reported nothing we can read.
    expect((float) $log->cost_usd)->toBe(0.0)
        ->and($log->cost_is_estimated)->toBeTrue();
    Log::shouldNotHaveReceived('warning');
});

it('still writes the row when the pricing package throws', function () {
    // The failure from an uncast AI_PRICING_OFFLINE=1: the package refuses a
    // non-boolean when it builds its resolver, on every call.
    config(['ai-pricing.offline' => '1']);
    priceAiModels(['openai:gpt-5.4' => costTestRates()]);

    $log = logCall(costHotel(), AiTriggerKind::GUEST_MESSAGE, [
        'inputTokens' => 1_000,
        'outputTokens' => 500,
    ]);

    // The call happened, so the report, the ceiling and the alert still see it.
    expect(AiUsageLog::count())->toBe(1)
        ->and((float) $log->cost_usd)->toBe(0.0)
        ->and($log->cost_is_estimated)->toBeTrue()
        ->and($log->input_tokens)->toBe(1_000)
        ->and($log->output_tokens)->toBe(500);
});

it('reads AI_PRICING_OFFLINE as a boolean whichever way it is written', function (string $value, bool $expected) {
    // env() reads $_SERVER and $_ENV before getenv(), so a value the host
    // already sets (a deploy's .env) would win over putenv() alone.
    $saved = [$_SERVER['AI_PRICING_OFFLINE'] ?? null, $_ENV['AI_PRICING_OFFLINE'] ?? null, getenv('AI_PRICING_OFFLINE')];
    $_SERVER['AI_PRICING_OFFLINE'] = $_ENV['AI_PRICING_OFFLINE'] = $value;
    putenv("AI_PRICING_OFFLINE={$value}");

    try {
        expect((require config_path('ai-pricing.php'))['offline'])->toBe($expected);
    } finally {
        [$server, $env, $process] = $saved;
        if ($server === null) {
            unset($_SERVER['AI_PRICING_OFFLINE']);
        } else {
            $_SERVER['AI_PRICING_OFFLINE'] = $server;
        }
        if ($env === null) {
            unset($_ENV['AI_PRICING_OFFLINE']);
        } else {
            $_ENV['AI_PRICING_OFFLINE'] = $env;
        }
        putenv($process === false ? 'AI_PRICING_OFFLINE' : "AI_PRICING_OFFLINE={$process}");
    }
})->with([
    ['1', true],
    ['0', false],
    ['true', true],
    ['false', false],
]);

it('does not bill openai reasoning twice, since openai counts it inside the completion count', function () {
    $log = logCall(costHotel(), AiTriggerKind::STAFF_REQUEST, [
        'inputTokens' => 0,
        'outputTokens' => 100_000,
        'reasoningTokens' => 40_000,
    ]);

    expect((float) $log->cost_usd)->toBe(1.0);
});

it('flags a call as estimated when a unit it used has no configured rate', function () {
    priceAiModels(['openai:gpt-5.4' => ['input_tokens' => '1.00', 'output_tokens' => '10.00']]);

    // Cached input was used but the model has no cached rate: the fresh part
    // is still priced, and the row says it is incomplete.
    $log = logCall(costHotel(), AiTriggerKind::STAFF_REQUEST, [
        'inputTokens' => 1_000_000,
        'cachedTokens' => 1_000_000,
    ]);

    expect((float) $log->cost_usd)->toBe(1.0)
        ->and($log->cost_is_estimated)->toBeTrue();
});

it('reports a call under the capability of the run it belongs to', function () {
    $hotel = costHotel();

    $log = AiCostContext::for(
        kind: AiTriggerKind::SCHEDULED_JOB,
        hotel: $hotel,
        agent: AiAgentName::INSIGHTS,
        callback: fn () => recorder()->record('InsightsAgent', 'openai', 'gpt-5.4', AiOperation::CHAT, 100, 10),
    );

    expect($log->capability)->toBe(AiAgentName::INSIGHTS);
});

it('reports a call nested inside a concierge turn under the concierge', function () {
    $hotel = costHotel();

    Embeddings::fake();

    // The turn opens the run; the embedding inside it is part of that work.
    AiCostContext::for(
        kind: AiTriggerKind::GUEST_MESSAGE,
        hotel: $hotel,
        agent: AiAgentName::CONCIERGE,
        callback: fn () => AiCostContext::for(
            kind: AiTriggerKind::GUEST_MESSAGE,
            hotel: $hotel,
            agent: AiAgentName::KNOWLEDGE,
            callback: fn () => Embeddings::for(['what time is breakfast'])->dimensions(1536)->generate(),
        ),
    );

    expect(AiUsageLog::sole()->capability)->toBe(AiAgentName::CONCIERGE);
});

it('reports a call made outside any run as unattributed', function () {
    Embeddings::fake();

    Embeddings::for(['an orphaned call'])->dimensions(1536)->generate();

    expect(AiUsageLog::sole()->capability)->toBe(AiAgentName::UNATTRIBUTED);
});

it('backfills the capability of existing calls from their run, then from their agent class', function () {
    $hotel = costHotel();
    $runId = (string) Str::uuid7();

    $row = function (string $agent, ?string $aiRunId = null) use ($hotel): string {
        $id = (string) Str::uuid7();

        DB::table('ai_usage_logs')->insert([
            'id' => $id,
            'hotel_group_id' => $hotel->hotel_group_id,
            'hotel_id' => $hotel->id,
            'agent' => $agent,
            'provider' => 'openai',
            'model' => 'gpt-5.4',
            'operation' => 'chat',
            'input_tokens' => 1,
            'output_tokens' => 1,
            'cached_tokens' => 0,
            'tool_calls' => 0,
            'cost_usd' => 0,
            'cost_is_estimated' => false,
            'succeeded' => true,
            'attempt' => 1,
            'trigger_kind' => 'guest_message',
            'ai_run_id' => $aiRunId,
            'capability' => 'unattributed',
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    };

    // The table the backfill reads went in spec 050, which recreates it on the way down.
    (require database_path('migrations/2026_12_26_000002_move_ai_activities_to_event_log.php'))->down();

    DB::table('ai_activities')->insert([
        'id' => $runId,
        'ai_run_id' => $runId,
        'hotel_id' => $hotel->id,
        'category' => 'ai_run',
        'agent' => 'guest_memory',
        'action' => 'run.completed',
        'result' => 'succeeded',
        'trigger_kind' => 'scheduled_job',
        'occurred_at' => now(),
        'created_at' => now(),
    ]);

    $fromRun = $row('Embeddings', $runId);
    $fromClass = $row('TurnSignalAgent');
    $orphan = $row('Reranking');

    (require database_path('migrations/2026_10_11_000002_add_capability_to_ai_usage_logs_table.php'))->backfill();

    $capability = fn (string $id) => DB::table('ai_usage_logs')->where('id', $id)->value('capability');

    expect($capability($fromRun))->toBe('guest_memory')
        ->and($capability($fromClass))->toBe('concierge')
        ->and($capability($orphan))->toBe('unattributed');
});

it('alerts the platform owner once a day when an account reaches its ceiling (spec 017)', function () {
    Notification::fake();
    config(['ops.alert_email' => 'ops@example.test', 'ai_cost.daily_ceiling_usd' => 10.00]);
    $hotel = costHotel();

    logCall($hotel, AiTriggerKind::GUEST_MESSAGE, ['inputTokens' => 12_000_000]);

    foreach ([1, 2] as $attempt) {
        expect(fn () => AiCostContext::for(kind: AiTriggerKind::STAFF_REQUEST, hotel: $hotel, callback: fn () => 'no'))
            ->toThrow(AiSpendCeilingExceededException::class);
    }

    $sent = Notification::sent(new AnonymousNotifiable, PlatformAlertNotification::class);

    expect($sent)->toHaveCount(1)
        ->and($sent->first()->subject)->toStartWith('[Ops] AI spend ceiling reached:')
        ->and(implode(' ', $sent->first()->lines))->toContain('$12.00 of a $10.00 ceiling');
});
