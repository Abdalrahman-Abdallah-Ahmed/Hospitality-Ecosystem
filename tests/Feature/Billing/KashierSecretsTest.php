<?php

use App\Models\GatewayEvent;
use App\Models\PaymentAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
| Spec 038, SC-006: Kashier's keys never reach a log line, a response, a
| stored event or an attempt, whatever happens.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'ops.alert_email' => 'ops@example.test']);
    Notification::fake();
    ksKashier();
});

it('never writes a Kashier key anywhere', function () {
    $secrets = ['ks-secret-value-123', 'ks-api-value-456'];
    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = $message->message.json_encode($message->context);
    });

    [$owner, , $order, $attempt] = ksCheckout();
    $responses = [
        blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->getContent(),
        ksWebhook(ksEvent($attempt, $order), str_repeat('f', 64))->getContent(),
        ksWebhook(ksEvent($attempt, $order, data: ['amount' => '0.01', 'transactionId' => 'TX-MISMATCH']))->getContent(),
        blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->getContent(),
    ];
    ksRespond('result', fn () => Http::response(['message' => 'boom'], 500));
    $this->travel(11)->seconds();
    $responses[] = blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->getContent();
    $responses[] = ksWebhook(ksEvent($attempt, $order))->getContent();

    $stored = json_encode([GatewayEvent::query()->get()->toArray(), PaymentAttempt::query()->get()->toArray()]);

    foreach ($secrets as $secret) {
        expect(implode("\n", $responses))->not->toContain($secret)
            ->and($stored)->not->toContain($secret)
            ->and(implode("\n", $logged))->not->toContain($secret);
    }

    expect($logged)->not->toBeEmpty();
});
