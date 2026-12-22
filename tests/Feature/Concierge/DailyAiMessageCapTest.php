<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\MeterFeature;
use App\Enums\Permission;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\CreditEntry;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\MeterEvent;
use App\Models\Task;
use App\Models\WhatsAppInboundMessage;
use App\Notifications\ThresholdNotification;
use App\Services\Concierge\DailyAiMessageCap;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 039, User Story 2: the hotel-wide daily AI message cap (FR-015 –
| FR-021; quickstart Q8, Q9, Q10 second half, Q11).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

function dcmMessage(Guest $guest, Hotel $hotel, string $text): ProcessInboundWhatsAppMessageJob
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

/** @param array<string, mixed> $values */
function dcmConcierge(Hotel $hotel, array $values): Hotel
{
    $settings = (array) $hotel->settings;
    $settings['ai_concierge'] = [...($settings['ai_concierge'] ?? []), ...$values];
    $hotel->forceFill(['settings' => $settings])->save();

    return $hotel->fresh();
}

it('warns once near the cap, then hands guests to staff with no AI call and no credits', function () {
    crRates(['ai_messages' => 1]);
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(array_fill(0, 12, 'Sure.'));
    [$owner, , [$hotel]] = blAccount();
    $hotel = dcmConcierge($hotel->fresh(), ['daily_message_cap' => 10, 'cap_holding_message' => 'Our team will reply very soon.']);
    $employee = fdEmployee($hotel, Permission::cases());
    $guest = gsGuest($hotel, ['phone_number' => '+201000000901']);

    foreach (range(1, 8) as $i) {
        dcmMessage($guest, $hotel, "Question {$i}");
    }

    Notification::assertSentTo($owner, ThresholdNotification::class, fn (ThresholdNotification $n) => $n->kind()->value === 'ai_cap.near');
    Notification::assertNotSentTo($employee, ThresholdNotification::class);

    dcmMessage($guest, $hotel, 'Question 9');
    dcmMessage($guest, $hotel, 'Question 10');

    Notification::assertSentToTimes($owner, ThresholdNotification::class, 2);
    Notification::assertSentTo($owner, ThresholdNotification::class, fn (ThresholdNotification $n) => $n->kind()->value === 'ai_cap.reached');
    $debits = CreditEntry::query()->where('kind', 'debit')->count();

    $capped = dcmMessage($guest, $hotel, 'Is the pool open?');
    $again = dcmMessage($guest, $hotel, 'Hello?');

    expect(app(DailyAiMessageCap::class)->used($hotel))->toBe(10)
        ->and(end($whatsApp->sent)['text'])->toBe('Our team will reply very soon.')
        ->and($capped->inbound->fresh()->status)->toBe(InboundMessageStatus::REPLIED)
        ->and($again->inbound->fresh()->status)->toBe(InboundMessageStatus::THROTTLED)
        ->and(CreditEntry::query()->where('kind', 'debit')->count())->toBe($debits)
        ->and(Task::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole()->description)
        ->toContain('Is the pool open?')->toContain('Hello?');

    // The next local day the concierge answers again.
    $this->travelTo(now()->addDay()->startOfDay()->addHours(9));
    dcmMessage($guest, $hotel, 'Good morning');

    expect(end($whatsApp->sent)['text'])->toBe('Sure.')
        ->and(app(DailyAiMessageCap::class)->used($hotel))->toBe(1);
});

it('uses the platform holding text in the guest\'s language when the hotel wrote none', function () {
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [, , [$hotel]] = blAccount();
    $hotel = dcmConcierge($hotel->fresh(), ['daily_message_cap' => 1]);
    $guest = gsGuest($hotel, ['phone_number' => '+201000000902', 'preferred_language' => 'ar']);
    app(MeteringService::class)->recordForHotel($hotel, MeterFeature::AI_MESSAGES, source: $guest, idempotencyKey: 'earlier');

    dcmMessage($guest, $hotel, 'مرحبا');

    expect($whatsApp->sent[0]['text'])->toBe(__('concierge.cap_holding_reply', [], 'ar'));
    GuestConciergeAgent::assertNeverPrompted();
});

it('applies a cap lowered below today\'s count at once', function () {
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(array_fill(0, 3, 'Sure.'));
    [, , [$hotel]] = blAccount();
    $guest = gsGuest($hotel, ['phone_number' => '+201000000903']);

    foreach (range(1, 3) as $i) {
        dcmMessage($guest, $hotel, "Question {$i}");
    }

    $hotel = dcmConcierge($hotel->fresh(), ['daily_message_cap' => 2]);
    dcmMessage($guest, $hotel, 'One more');

    expect(end($whatsApp->sent)['text'])->toBe(__('concierge.cap_holding_reply'))
        ->and(MeterEvent::query()->where('feature_code', 'ai_messages')->count())->toBe(3);
});

it('counts guest replies and proactive messages, not admin advisor turns', function () {
    [$owner, , [$hotel]] = blAccount();
    $guest = gsGuest($hotel);
    $metering = app(MeteringService::class);

    $metering->recordForHotel($hotel, MeterFeature::AI_MESSAGES, source: $guest, idempotencyKey: 'guest-1');
    $metering->recordForHotel($hotel, MeterFeature::AI_MESSAGES, source: $owner, idempotencyKey: 'advisor-1');
    $metering->recordForHotel($hotel, MeterFeature::PROACTIVE_MESSAGES_SENT, idempotencyKey: 'proactive-1');

    expect(app(DailyAiMessageCap::class)->used($hotel))->toBe(2);
});

it('counts in the hotel\'s own local day', function () {
    [, , [$east, $west]] = blAccount([0, 0]);
    $east->forceFill(['timezone' => 'Asia/Riyadh'])->save();
    $west->forceFill(['timezone' => 'UTC'])->save();
    $metering = app(MeteringService::class);

    $this->travelTo(now()->startOfDay()->addHours(20)); // 23:00 in Riyadh
    $metering->recordForHotel($east->fresh(), MeterFeature::PROACTIVE_MESSAGES_SENT, idempotencyKey: 'east');
    $metering->recordForHotel($west->fresh(), MeterFeature::PROACTIVE_MESSAGES_SENT, idempotencyKey: 'west');

    $this->travel(2)->hours(); // 01:00 the next day in Riyadh, still today in UTC
    $cap = app(DailyAiMessageCap::class);

    expect($cap->used($east->fresh()))->toBe(0)
        ->and($cap->used($west->fresh()))->toBe(1);
});

it('has no cap until one is set', function () {
    [, , [$hotel]] = blAccount();

    expect(app(DailyAiMessageCap::class)->cap($hotel))->toBeNull()
        ->and(app(DailyAiMessageCap::class)->reached($hotel))->toBeFalse();

    $hotel->hotelGroup->forceFill(['settings' => ['ai_concierge' => ['daily_message_cap' => 200]]])->save();
    $hotel = dcmConcierge($hotel->fresh(), ['daily_message_cap' => 50]);

    expect(app(DailyAiMessageCap::class)->cap($hotel))->toBe(50);
});
