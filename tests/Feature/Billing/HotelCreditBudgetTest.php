<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\AiTriggerKind;
use App\Enums\InboundMessageStatus;
use App\Enums\KnowledgeDocumentFailure;
use App\Enums\MeterFeature;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Exceptions\HotelCreditLimitReachedException;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\CreditBalance;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Notifications\ThresholdNotification;
use App\Services\Billing\HotelCreditBudget;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use App\Support\Ai\AiCostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 039, User Story 2: the owner's monthly credit limit per hotel
| (FR-044 – FR-047, FR-049; quickstart Q15).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    config(['billing.trial_credit_allowance' => 100]);
    crRates(['ai_messages' => 1]);
    Notification::fake();
    Sleep::fake();
});

/** @param array<string, int|null> $limits */
function hcbLimits(User $owner, array $limits): void
{
    test()->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['hotel_limits' => $limits]])
        ->assertOk();
}

it('tells the admins near the limit, then stops that hotel\'s AI and no other', function () {
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [$owner, , [$a, $b]] = blAccount([10, 10]);
    hcbLimits($owner, [$a->id => 10]);
    $budget = app(HotelCreditBudget::class);

    crMeter($a, MeterFeature::AI_MESSAGES, 8);
    Notification::assertSentTo($owner, ThresholdNotification::class, fn ($n) => $n->kind()->value === 'credit_limit.near');

    crMeter($a, MeterFeature::AI_MESSAGES, 2);
    Notification::assertSentTo($owner, ThresholdNotification::class, fn ($n) => $n->kind()->value === 'credit_limit.reached');
    expect($budget->used($a->fresh()))->toBe(10)->and($budget->reached($a->fresh()))->toBeTrue();

    // The hotel's other AI is refused, as when the account has no credits.
    expect(fn () => AiCostContext::for(AiTriggerKind::STAFF_REQUEST, $a->fresh(), callback: fn () => null))
        ->toThrow(HotelCreditLimitReachedException::class);
    expect(AiCostContext::for(AiTriggerKind::STAFF_REQUEST, $b->fresh(), callback: fn () => 'ok'))->toBe('ok');

    // A guest gets the holding message and staff, with no AI call.
    $guest = gsGuest($a, ['phone_number' => '+201000000950']);
    $job = new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => $guest->phone_number, 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: $guest->phone_number,
        messageText: 'Is the spa open?',
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $a->fresh(),
        reservation: null,
        devicePaired: true,
    );
    $job->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    expect($whatsApp->sent[0]['text'])->toBe(__('concierge.cap_holding_reply'));
    GuestConciergeAgent::assertNeverPrompted();

    // Raising the limit opens it again at once.
    hcbLimits($owner, [$a->id => 50]);
    expect($budget->reached($a->fresh()))->toBeFalse();
});

it('starts counting again when the period changes', function () {
    [$owner, $account, [$hotel]] = blAccount();
    hcbLimits($owner, [$hotel->id => 5]);
    crMeter($hotel, MeterFeature::AI_MESSAGES, 5);

    expect(app(HotelCreditBudget::class)->reached($hotel->fresh()))->toBeTrue();

    $this->travel(1)->minutes();
    CreditBalance::query()->whereKey($account->id)->update(['period_started_at' => now()]);

    expect(app(HotelCreditBudget::class)->used($hotel->fresh()))->toBe(0);
});

it('leaves the limits to the owner, for the account\'s own hotels', function () {
    [$owner, , [$a, $b]] = blAccount([10, 10]);
    [, , [$foreign]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $a->id]);

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['hotel_limits' => [$a->id => 10]]])
        ->assertForbidden();

    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['hotel_limits' => [$foreign->id => 10]]])
        ->assertUnprocessable();

    // A key that is not a hotel id is refused, not a server error.
    $this->withHeaders(apiHeaders())->actingAs($owner, 'sanctum')
        ->patchJson('/api/settings/account/credit_budget', ['values' => ['hotel_limits' => ['abc' => 10]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['values.hotel_limits']);

    hcbLimits($owner, [$a->id => 10, $b->id => 20]);
    hcbLimits($owner, [$b->id => null]);

    // An admin who reaches hotel A only sees hotel A's limit.
    $body = $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/settings/account/credit_budget')->assertOk()->json('body');

    expect($body['hotel_limits']['value'])->toBe([$a->id => 10])
        ->and(collect($body['hotels'])->pluck('hotel_id')->all())->toBe([$a->id])
        ->and($body['hotels'][0]['limit'])->toBe(10);
});

it('blocks knowledge indexing at the limit the same way as an empty balance', function () {
    [, , [$hotel]] = blAccount();

    expect(KnowledgeDocumentFailure::forRefusal(new HotelCreditLimitReachedException($hotel)))
        ->toBe(KnowledgeDocumentFailure::CREDITS_EXHAUSTED);
});
