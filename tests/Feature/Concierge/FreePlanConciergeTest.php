<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\PitchGate;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\CreditEntry;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Services\Billing\Subscriptions;
use App\Services\Metering\MeteringService;
use App\Services\Pitching\PitchEligibilityService;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 044: on the Free plan the concierge keeps answering guests and spends
| credits (FR-011: without offers), and an admin asking the advisor on
| WhatsApp is told it is not in the plan.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

function fpcMessage(Guest|User $sender, Hotel $hotel, string $text): ProcessInboundWhatsAppMessageJob
{
    $job = new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => $sender->phone_number, 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: $sender->phone_number,
        messageText: $text,
        senderType: $sender instanceof Guest ? SenderType::GUEST : SenderType::ADMIN,
        sender: $sender,
        hotel: $hotel,
        reservation: null,
        devicePaired: true,
    );
    $job->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    return $job;
}

/** A hotel whose account is on the Free plan. @return array{0: User, 1: Hotel} */
function fpcFreeHotel(): array
{
    crRates(['ai_messages' => 1]);
    blFreePlan();
    [$owner, $account, [$hotel]] = blAccount();
    app(Subscriptions::class)->moveToFree($account->subscription, 'trial_ended');

    return [$owner, $hotel->fresh()];
}

it('answers guests on Free and spends credits', function () {
    [, $hotel] = fpcFreeHotel();
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(['Breakfast is from 7 to 10.']);
    $guest = gsGuest($hotel, ['phone_number' => '+201000000888']);

    fpcMessage($guest, $hotel, 'When is breakfast?');

    expect($whatsApp->sent)->toHaveCount(1)
        ->and($whatsApp->sent[0]['text'])->toBe('Breakfast is from 7 to 10.')
        ->and(CreditEntry::query()->where('kind', 'debit')->count())->toBeGreaterThan(0);
});

it('blocks pitching on a plan without recommendations (FR-011)', function () {
    [, $hotel] = fpcFreeHotel();
    $guest = gsGuest($hotel);

    $report = app(PitchEligibilityService::class)->evaluateCheapGates($guest, $hotel, null, now());

    expect($report->blocked(PitchGate::NOT_IN_PLAN))->toBeTrue();
});

it('does not report the plan gate on a plan with recommendations', function () {
    blPlan('starter');
    [, $account, [$hotel]] = blAccount();

    $report = app(PitchEligibilityService::class)->evaluateCheapGates(gsGuest($hotel), $hotel, null, now());

    expect(collect($report->toArray())->pluck('gate'))->not->toContain(PitchGate::NOT_IN_PLAN->value);
});

it('tells an admin on WhatsApp that the advisor is not in the plan', function () {
    [$owner, $hotel] = fpcFreeHotel();
    $owner->update(['phone_number' => '+201000000999']);
    $whatsApp = gsFakeWhatsApp();
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    fpcMessage($owner->fresh(), $hotel, 'How many arrivals today?');

    AdminAdvisorAgent::assertNeverPrompted();
    expect($whatsApp->sent[0]['text'] ?? null)->toBe(__('billing.not_in_plan_whatsapp_reply'));
});
