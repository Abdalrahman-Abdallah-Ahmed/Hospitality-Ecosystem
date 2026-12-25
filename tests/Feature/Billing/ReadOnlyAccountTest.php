<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Agents\InsightsAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\CreateAiInsightsJob;
use App\Jobs\EvaluateProactiveTriggersJob;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\HotelGroup;
use App\Models\WhatsAppInboundMessage;
use App\Services\Billing\Subscriptions;
use App\Services\Metering\MeteringService;
use App\Services\Proactive\ProactiveTriggerFinder;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 034, US3: an expired trial is read-only. Writes answer 402, reads work,
| and no AI runs or proactive message goes out until a plan is paid.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

function roExpire(HotelGroup $account): void
{
    test()->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);
}

it('expires a trial past its end (US3-1)', function () {
    [, $account] = blAccount();

    roExpire($account);

    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.expired']);
});

it('refuses writes with 402 and keeps reads working (US3-2, US3-3)', function () {
    [$owner, $account, [$hotel]] = blAccount();
    roExpire($account);

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $owner->hotel_id])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'subscription_inactive')
        ->assertJsonPath('body.state', 'expired');
    blCall($owner, 'PUT', "/api/hotel/{$hotel->id}", ['name' => 'Renamed'])->assertStatus(402);

    blCall($owner, 'GET', '/api/activity-category')->assertOk();
    blCall($owner, 'GET', '/api/user')->assertOk();
    blCall($owner, 'GET', '/api/subscription')->assertOk()->assertJsonPath('body.state', 'expired');
});

it('shows sales but records none while read-only (spec 049)', function () {
    config(['features.sales' => true]);
    [$owner, $account, [$hotel]] = blAccount();
    $sale = makeSale($hotel);
    $booking = slBooking($hotel);
    $type = avType($hotel, 'Deluxe');
    avRooms($hotel, $type, 1);
    $reservation = fdBook($hotel, $type, [null]);
    roExpire($account);

    blCall($owner, 'GET', '/api/sales')->assertOk();
    blCall($owner, 'GET', '/api/sales/summary')->assertOk();
    blCall($owner, 'POST', '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3])->assertStatus(402);
    blCall($owner, 'POST', "/api/booking/{$booking->id}/pay")->assertStatus(402);
    blCall($owner, 'POST', "/api/reservation/{$reservation->id}/payments")->assertStatus(402);
    blCall($owner, 'POST', '/api/sales/import')->assertStatus(402);
    blCall($owner, 'POST', "/api/sales/{$sale->id}/void", ['reason' => 'Mistake'])->assertStatus(402);
});

it('lets the owner choose a plan while read-only, and paying restores writes (US3-4)', function () {
    [$owner, $account] = blAccount();
    roExpire($account);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('starter')->plan_id])->assertCreated();
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $owner->hotel_id])->assertStatus(402);

    blPay($account->subscription->fresh()->pendingOrder, 'paid');

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $owner->hotel_id])->assertCreated();
});

it('answers a guest with the unavailable reply and no AI run (US3-5)', function () {
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [, $account, [$hotel]] = blAccount();
    $guest = gsGuest($hotel, ['phone_number' => '+201000000888']);
    roExpire($account);

    $job = new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => '201000000888', 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: '201000000888',
        messageText: 'Is breakfast included?',
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $hotel,
        reservation: null,
        devicePaired: true,
    );
    $job->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    expect($whatsApp->sent[0]['text'] ?? null)->toBe(ProcessInboundWhatsAppMessageJob::UNAVAILABLE_REPLY)
        ->and($job->inbound->fresh()->status)->toBe(InboundMessageStatus::REPLIED)
        ->and(aiEntries()->latest('id')->first()?->reason)->toBe('subscription_inactive');

    GuestConciergeAgent::assertNeverPrompted();
});

it('ends a scheduled AI job cleanly instead of failing it (G1)', function () {
    InsightsAgent::fake()->preventStrayPrompts();
    [$owner, $account] = blAccount();
    roExpire($account);

    // Through the job middleware, as a worker runs it: refused, ended, not failed.
    Bus::dispatchSync(new CreateAiInsightsJob(['user' => $owner]));

    InsightsAgent::assertNeverPrompted();
});

it('sends no proactive messages for a read-only account (G2)', function () {
    [, $account, [$hotel]] = blAccount();
    rapProactiveOn($hotel);
    roExpire($account);

    $this->mock(ProactiveTriggerFinder::class)->shouldNotReceive('find');

    app()->call([new EvaluateProactiveTriggersJob, 'handle']);
});

it('still evaluates proactive triggers during a trial', function () {
    [, , [$hotel]] = blAccount();
    rapProactiveOn($hotel);

    $this->mock(ProactiveTriggerFinder::class)->shouldReceive('find')->andReturn([]);

    app()->call([new EvaluateProactiveTriggersJob, 'handle']);
});

it('keeps a user\'s own security working for a read-only account (spec 039, FR-042)', function () {
    [$owner, $account] = blAccount();
    $account->subscription()->update(['state' => SubscriptionState::EXPIRED]);
    $token = $owner->createToken('api')->plainTextToken;
    $other = $owner->createToken('other')->plainTextToken;
    app('auth')->forgetGuards();

    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->putJson('/api/user/password', ['current_password' => 'password', 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'])
        ->assertOk();

    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->deleteJson('/api/user/sessions')
        ->assertOk()
        ->assertJsonPath('body.revoked', 1);
});
