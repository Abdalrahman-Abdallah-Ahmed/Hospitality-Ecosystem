<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\CreditGrantSource;
use App\Enums\GuestSignal;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\CreditEntry;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\MeterEvent;
use App\Models\Task;
use App\Models\WhatsAppInboundMessage;
use App\Services\Billing\CreditLedger;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 035, US2 / FR-019: at 0 credits a guest is never left silent. Every
| message reaches staff; the guest is told at most once a day; no AI runs.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

function wceMessage(Guest $guest, Hotel $hotel, string $text): ProcessInboundWhatsAppMessageJob
{
    $job = new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => $guest->phone_number, 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: $guest->phone_number,
        messageText: $text,
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $hotel,
        reservation: null,
        devicePaired: true,
    );
    $job->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    return $job;
}

it('escalates every message, replies once in 24 hours, and runs no AI (US2-2)', function () {
    crRates(['ai_messages' => 1]);
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [, $account, [$hotel]] = blAccount();
    $guest = gsGuest($hotel, ['phone_number' => '+201000000777']);
    crDrain($account);

    $first = wceMessage($guest, $hotel, 'Is breakfast included?');
    $second = wceMessage($guest, $hotel, 'And parking?');

    $escalation = Task::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole();

    expect($whatsApp->sent)->toHaveCount(1)
        ->and($whatsApp->sent[0]['text'])->toBe(__('billing.credits_exhausted_guest_reply'))
        ->and($first->inbound->fresh()->status)->toBe(InboundMessageStatus::REPLIED)
        ->and($second->inbound->fresh()->status)->toBe(InboundMessageStatus::THROTTLED)
        ->and($escalation->guest_signal)->toBe(GuestSignal::ESCALATION)
        ->and($escalation->description)->toContain('Is breakfast included?')->toContain('And parking?')
        ->and(MeterEvent::query()->where('feature_code', 'ai_messages')->count())->toBe(0)
        ->and(CreditEntry::query()->where('kind', 'debit')->count())->toBe(0);

    GuestConciergeAgent::assertNeverPrompted();

    $this->travelTo(now()->addHours(25));
    wceMessage($guest, $hotel, 'Hello again');

    expect($whatsApp->sent)->toHaveCount(2);
});

it('answers an Arabic-speaking guest in Arabic', function () {
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [, $account, [$hotel]] = blAccount();
    $guest = gsGuest($hotel, ['phone_number' => '+201000000778', 'preferred_language' => 'ar']);
    crDrain($account);

    wceMessage($guest, $hotel, 'مرحبا');

    expect($whatsApp->sent[0]['text'])->toBe(__('billing.credits_exhausted_guest_reply', [], 'ar'));
});

it('lets a reply already running finish and debits it in full (FR-021)', function () {
    crRates(['ai_messages' => 3]);
    gsFakeWhatsApp();
    GuestConciergeAgent::fake(['Yes, from 7 to 10.']);
    [, $account, [$hotel]] = blAccount();
    $guest = gsGuest($hotel, ['phone_number' => '+201000000779']);
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:one');

    wceMessage($guest, $hotel, 'Is breakfast included?');

    expect(crAvailable($account))->toBe(-2);
});
