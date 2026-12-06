<?php

use App\Models\PaymentAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, FR-028: hotel responses never carry the provider, its token,
| session ids, fees or the raw event. Fails by key.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    pyFake();
});

/** Every key anywhere in a decoded body. */
function pvKeys(array $body): array
{
    $keys = [];

    foreach ($body as $key => $value) {
        $keys[] = $key;

        if (is_array($value)) {
            $keys = [...$keys, ...pvKeys($value)];
        }
    }

    return array_values(array_unique(array_filter($keys, 'is_string')));
}

it('keeps provider data out of every hotel billing response', function () {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));
    pyPaidEvent($order, $attempt)->assertOk(); // a gateway payment, with its provider data stored

    $bodies = [
        blCall($owner, 'GET', '/api/subscription')->json(),
        blCall($owner, 'GET', '/api/subscription/orders')->json(),
        blCall($owner, 'GET', "/api/subscription/orders/{$order->id}")->json(),
        blCall($owner, 'GET', '/api/subscription/payments')->json(),
    ];

    $forbidden = ['provider', 'provider_token', 'provider_session_id', 'payload', 'fee', 'provider_reference', 'token'];

    foreach ($bodies as $body) {
        expect(array_values(array_intersect($forbidden, pvKeys($body))))->toBe([]);
    }
});
