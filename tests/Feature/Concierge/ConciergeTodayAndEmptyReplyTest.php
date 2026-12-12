<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\WhatsAppInboundMessage;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
| Found by the first AI evaluation run (spec 040): the Concierge did not know
| the hotel's date, so "tomorrow" was booked on the wrong day; and a turn that
| ran out of steps sent the guest a blank WhatsApp message.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Queue::fake();
    Notification::fake();
});

it('tells the concierge the hotel\'s date, in the hotel\'s time zone', function () {
    [, $hotel] = gsHotel('Africa/Cairo');

    // 23:30 UTC is already the next day in Cairo.
    $this->travelTo(CarbonImmutable::parse('2027-03-10 23:30', 'UTC'));

    $instructions = (string) GuestConciergeAgent::make(guest: gsGuest($hotel), hotel: $hotel)->instructions();

    expect($instructions)->toContain('Today at the hotel is Thursday, 2027-03-11. Dates the guest gives ("tomorrow", "Friday") are hotel dates.');
});

it('never sends the guest a blank message when the concierge returns no text', function () {
    [, $hotel] = gsHotel();
    $guest = gsGuest($hotel);
    $whatsApp = gsFakeWhatsApp();
    GuestConciergeAgent::fake(['']);

    $inbound = WhatsAppInboundMessage::create(['phone_number' => $guest->phone_number, 'status' => InboundMessageStatus::RECEIVED]);
    (new ProcessInboundWhatsAppMessageJob(
        inbound: $inbound,
        phoneNumber: $guest->phone_number,
        messageText: 'Hello?',
        senderType: SenderType::GUEST,
        sender: $guest,
        hotel: $hotel,
        reservation: null,
        devicePaired: false,
    ))->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    expect($whatsApp->sent)->toHaveCount(1)
        ->and($whatsApp->sent[0]['text'])->toBe(ProcessInboundWhatsAppMessageJob::FAILED_REPLY);
});
