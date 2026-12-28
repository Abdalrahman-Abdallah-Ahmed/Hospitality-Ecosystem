<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Task;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Services\Billing\Subscriptions;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
| Spec 053, R9: the fixed WhatsApp replies are in the reader's language: the
| guest's, or the paired staff member's own choice.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

function wrlReply(Guest|User $sender, Hotel $hotel, string $text = 'Hello', bool $paired = true): ?string
{
    $whatsApp = gsFakeWhatsApp();
    (new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => '201000000777', 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: '201000000777',
        messageText: $text,
        senderType: $sender instanceof Guest ? SenderType::GUEST : SenderType::ADMIN,
        sender: $sender,
        hotel: $hotel,
        reservation: null,
        devicePaired: $paired,
    ))->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    return $whatsApp->sent[0]['text'] ?? null;
}

dataset('reply languages', ['en', 'ar']);

it('tells a guest it cannot answer in their language', function (string $language) {
    GuestConciergeAgent::fake()->preventStrayPrompts();
    [, $account, [$hotel]] = blAccount();
    // Read-only: the trial ended unpaid, so no AI runs.
    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    $guest = gsGuest($hotel, ['preferred_language' => $language]);

    expect(wrlReply($guest, $hotel))->toBe(__('suspension.guest_reply', [], $language));
})->with('reply languages');

it('tells a paired staff member the credits are out in their own language', function (string $language) {
    AdminAdvisorAgent::fake()->preventStrayPrompts();
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    $admin = adminOfHotel($hotel);
    $admin->forceFill(['locale' => $language])->save();
    crDrain($account);

    expect(wrlReply($admin, $hotel))->toBe(__('billing.credits_exhausted', [], $language));
})->with('reply languages');

it('tells a paired staff member the advisor is not in the plan in their own language', function (string $language) {
    AdminAdvisorAgent::fake()->preventStrayPrompts();
    crRates(['ai_messages' => 1]);
    blFreePlan();
    [$owner, $account, [$hotel]] = blAccount();
    app(Subscriptions::class)->moveToFree($account->subscription, 'trial_ended');
    $owner->forceFill(['locale' => $language])->save();

    expect(wrlReply($owner->fresh(), $hotel->fresh()))->toBe(__('billing.not_in_plan_whatsapp_reply', [], $language));
})->with('reply languages');

it('writes why staff got the message in the hotel\'s language, with the guest\'s own words', function () {
    crRates(['ai_messages' => 1]);
    [, $account, [$hotel]] = blAccount();
    hotelSpeaks($hotel, 'ar');
    crDrain($account);
    $guest = gsGuest($hotel, ['preferred_language' => 'en']);

    expect(wrlReply($guest, $hotel, 'Is breakfast included?'))->toBe(__('billing.credits_exhausted_guest_reply', [], 'en'))
        ->and(Task::withoutGlobalScope('hotel')->where('guest_id', $guest->id)->sole()->description)
        ->toStartWith('نفد رصيد الذكاء الاصطناعي')->toEndWith('Is breakfast included?');
});

it('says something went wrong in the reader\'s language', function (string $language) {
    crRates(['ai_messages' => 1]);
    [, , [$hotel]] = blAccount();
    // The other language, so neither the hotel nor the process decides.
    hotelSpeaks($hotel, $language === 'ar' ? 'en' : 'ar');
    $fail = fn () => throw new RuntimeException('The provider is down.');
    GuestConciergeAgent::fake($fail);
    AdminAdvisorAgent::fake($fail);
    $admin = adminOfHotel($hotel);
    $admin->forceFill(['locale' => $language])->save();

    expect(wrlReply(gsGuest($hotel, ['preferred_language' => $language]), $hotel))->toBe(__('concierge.failed_reply', [], $language))
        ->and(wrlReply($admin, $hotel))->toBe(__('concierge.failed_reply', [], $language));
})->with('reply languages');

it('tells an unpaired staff member to pair in their own language', function (string $language) {
    AdminAdvisorAgent::fake()->preventStrayPrompts();
    [, , [$hotel]] = blAccount();
    $admin = adminOfHotel($hotel);
    $admin->forceFill(['locale' => $language])->save();

    expect(wrlReply($admin, $hotel, paired: false))->toBe(__('concierge.not_paired_reply', [], $language));
})->with('reply languages');
