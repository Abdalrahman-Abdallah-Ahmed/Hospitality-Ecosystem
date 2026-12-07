<?php

namespace App\Services\Billing\Gateway\Drivers;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventType;
use App\Exceptions\Billing\GatewayUnavailable;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Exceptions\Billing\OnlinePaymentUnavailable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\CheckoutSession;
use App\Services\Billing\Gateway\GatewayEventData;
use App\Support\Billing\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Uri;

/**
 * Kashier hosted payment sessions (spec 038). The owner is sent to Kashier's
 * page by a full-page redirect; nothing the browser brings back is read. A
 * payment is known from Kashier's signed webhook or from asking Kashier for
 * the session's result, and both give the same event id, so it is applied once.
 *
 * Our attempt id is Kashier's `order` (merchantOrderId); the order is found
 * from the attempt. No card is saved. Keys are read here only and never put in
 * a log, an exception message or an event payload.
 *
 * See specs/038-kashier-payment-sessions/research.md (R3, R5, R7). The two
 * response shapes Kashier does not document are parsed in sessionIdFrom() and
 * transactionFrom() only (R11).
 */
class KashierGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'x-kashier-signature';

    private const CURRENCIES = ['EGP', 'USD', 'GBP', 'EUR'];

    /** Fields Kashier must have signed before anything is acted on (FR-012). */
    private const SIGNED_FIELDS = ['status', 'amount', 'currency', 'merchantOrderId'];

    /** The missing-settings warning is logged once per driver instance. */
    private bool $warned = false;

    public function name(): string
    {
        return 'kashier';
    }

    public function available(): bool
    {
        $missing = array_values(array_filter(['merchant_id', 'secret_key', 'api_key'], fn (string $key) => blank($this->setting($key))));

        if (! in_array($this->setting('mode'), ['test', 'live'], true)) {
            $missing[] = 'mode';
        }

        if ($missing !== [] && ! $this->warned) {
            $this->warned = true;
            Log::warning('Kashier gateway is not configured.', ['settings' => $missing]);
        }

        return $missing === [];
    }

    public function supportsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), self::CURRENCIES, true);
    }

    public function checkout(Order $order, PaymentAttempt $attempt, string $returnUrl): CheckoutSession
    {
        $this->assertAvailable();
        $expiresAt = now()->addMinutes(max(1, (int) $this->setting('session_minutes')))->utc();
        $email = $attempt->startedBy?->email;

        $body = array_filter([
            'merchantId' => $this->setting('merchant_id'),
            'order' => $attempt->id,
            'amount' => self::toDecimal((int) $order->total_minor, $order->currency),
            'currency' => strtoupper($order->currency),
            'type' => 'one-time',
            'paymentType' => 'credit',
            'allowedMethods' => $this->setting('allowed_methods'),
            'defaultMethod' => 'card',
            'enable3DS' => true,
            // 'saveCard' => false,
            'retrieveSavedCard' => false,
            'manualCapture' => false,
            'expireAt' => $expiresAt->format('Y-m-d\TH:i:s.v\Z'),
            'maxFailureAttempts' => max(1, (int) config('billing.gateway.failed_tries_per_page')),
            'merchantRedirect' => (string) Uri::of($returnUrl)->withQuery(['attempt' => $attempt->id]),
            'failureRedirect' => true,
            'serverWebhook' => $this->webhookUrl(),
            'customer' => array_filter(['email' => $email, 'reference' => $order->hotel_group_id]),
            'display' => app()->getLocale() === 'ar' ? 'ar' : 'en',
            'interactionSource' => 'ECOMMERCE',
            'description' => 'Order '.$order->kind->value.' '.substr($order->id, 0, 8),
        ], fn ($value) => $value !== null);

        $response = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Authorization' => $this->setting('secret_key'), 'api-key' => $this->setting('api_key')])
            ->post($this->baseUrl().'/v3/payment/sessions', $body), 'create session');

        $url = $response->json('sessionUrl');

        if (! $response->successful() || ! is_string($url) || $url === '') {
            $this->providerError('create session', $response);
        }

        return new CheckoutSession($url, $this->sessionIdFrom($response, $url), $expiresAt);
    }

    public function parseWebhook(Request $request): GatewayEventData
    {
        $this->assertAvailable();
        $body = json_decode($request->getContent(), true);
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        $keys = is_array($data) ? ($data['signatureKeys'] ?? null) : null;

        if (! is_array($data) || ! is_string($body['event'] ?? null) || ! is_array($keys) || $keys === [] || array_filter($keys, 'is_string') !== $keys) {
            throw new InvalidGatewaySignature('Kashier event is malformed.');
        }

        $signature = strtolower((string) $request->header(self::SIGNATURE_HEADER));

        if ($signature === '' || ! hash_equals($this->sign($data, $keys), $signature)) {
            throw new InvalidGatewaySignature('Kashier signature does not verify.');
        }

        if (array_diff(self::SIGNED_FIELDS, $keys) !== []) {
            throw new InvalidGatewaySignature('Kashier event does not sign its status, amount, currency and order.');
        }

        if (self::scalar($data['transactionId'] ?? null) === '') {
            throw new InvalidGatewaySignature('Kashier event names no transaction.');
        }

        return $this->toEventData($body['event'], $data);
    }

    public function fetchResult(PaymentAttempt $attempt): ?GatewayEventData
    {
        $this->assertAvailable();

        if (! $attempt->provider_session_id) {
            return null;
        }

        $response = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Authorization' => $this->setting('secret_key')])
            ->get($this->baseUrl().'/v3/payment/sessions/'.rawurlencode($attempt->provider_session_id).'/payment'), 'session result');

        if ($response->notFound()) {
            return null;
        }

        if (! $response->successful()) {
            $this->providerError('session result', $response);
        }

        $transaction = $this->transactionFrom($response);

        if ($transaction === null) {
            return null;
        }

        // Our own authenticated call: no signature, but it always names our attempt.
        $transaction['merchantOrderId'] ??= $attempt->id;
        $event = $this->toEventData(self::scalar($transaction['event'] ?? null) ?: 'pay', $transaction);

        // Stored under the webhook's id, so an incomplete answer must never
        // take its place: the webhook or a later check settles it instead.
        if ($event->amountMinor === null || $event->currency === null || $event->providerReference === null) {
            Log::warning('Kashier session result is incomplete; left for the webhook.', ['attempt' => $attempt->id]);

            return null;
        }

        return $event;
    }

    public function receiptUrl(Payment $payment): ?string
    {
        return null;
    }

    /** Integer minor units as Kashier's decimal amount: 342000 EGP → "3420.00". */
    public static function toDecimal(int $minor, string $currency): string
    {
        $places = Money::minorUnits($currency);

        if ($places === 0) {
            return (string) $minor;
        }

        $unit = 10 ** $places;

        return intdiv($minor, $unit).'.'.str_pad((string) ($minor % $unit), $places, '0', STR_PAD_LEFT);
    }

    /**
     * Kashier's amount as integer minor units of $currency, or null if it is
     * not a plain non-negative number with at most the currency's decimals.
     */
    public static function toMinor(mixed $amount, string $currency): ?int
    {
        $places = Money::minorUnits($currency);
        $text = is_string($amount) ? trim($amount) : (is_int($amount) || is_float($amount) ? (string) $amount : '');

        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $text, $match) || strlen($match[2] ?? '') > $places) {
            return null;
        }

        return (int) $match[1] * 10 ** $places + (int) str_pad($match[2] ?? '', $places, '0');
    }

    /**
     * HMAC-SHA256 over the signed fields, sorted, as `key=value` joined by `&`
     * with each value URL-encoded, keyed with the payment API key (R5).
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    public function sign(array $data, array $keys): string
    {
        sort($keys);
        $pairs = array_map(fn (string $key) => $key.'='.rawurlencode(self::scalar($data[$key] ?? '')), $keys);

        return hash_hmac('sha256', implode('&', $pairs), (string) $this->setting('api_key'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toEventData(string $event, array $data): GatewayEventData
    {
        $status = strtoupper(self::scalar($data['status'] ?? null));
        $transactionId = self::scalar($data['transactionId'] ?? null);
        $message = $data['transactionResponseMessage'] ?? null;
        $failure = trim(self::scalar($data['transactionResponseCode'] ?? null).' '.self::scalar(is_array($message) ? ($message['en'] ?? null) : $message));
        $currency = strtoupper(self::scalar($data['currency'] ?? null)) ?: null;
        $attemptId = self::scalar($data['merchantOrderId'] ?? null);
        $type = self::typeOf($event, $status);

        // A refund's own amount keeps two partial refunds of one payment apart.
        $eventId = "{$event}:{$transactionId}:{$status}".($type === GatewayEventType::REFUNDED ? ':'.self::scalar($data['amount'] ?? null) : '');

        // Only the card's brand and masked number are kept: Kashier also sends
        // card tokens, the holder's name and expiry (`card`, `sourceOfFunds`)
        // and the payer's IP (`metaData`), none of which is stored.
        $card = $data['card'] ?? $data['sourceOfFunds'] ?? null;
        $info = is_array($card) ? (is_array($card['cardInfo'] ?? null) ? $card['cardInfo'] : $card) : [];
        $payload = array_diff_key($data, array_flip(['card', 'sourceOfFunds', 'metaData']));

        if ($info !== []) {
            $payload['card'] = ['cardBrand' => $info['cardBrand'] ?? null, 'maskedCard' => $info['maskedCard'] ?? null];
        }

        return new GatewayEventData(
            providerEventId: $eventId,
            type: $type,
            orderId: null,
            attemptId: $attemptId !== '' ? $attemptId : null,
            amountMinor: $currency ? self::toMinor($data['amount'] ?? null, $currency) : null,
            currency: $currency,
            providerReference: $transactionId !== '' ? $transactionId : null,
            failureReason: $status === 'FAILURE' && $failure !== '' ? mb_substr($failure, 0, 255) : null,
            payload: ['event' => $event, ...$payload],
        );
    }

    /** Kashier's event and status as a platform event type (FR-014). */
    private static function typeOf(string $event, string $status): GatewayEventType
    {
        return match (true) {
            $status === 'SUCCESS' && in_array($event, ['pay', 'capture'], true) => GatewayEventType::PAYMENT_SUCCEEDED,
            $status === 'FAILURE' && in_array($event, ['pay', 'capture', 'reject'], true) => GatewayEventType::PAYMENT_FAILED,
            $status === 'SUCCESS' && in_array($event, ['refund', 'partial_refund', 'void', 'reversal'], true) => GatewayEventType::REFUNDED,
            default => GatewayEventType::OTHER,
        };
    }

    /**
     * R11: Kashier documents only `sessionUrl`. The id is `_id`, or the
     * segment after `/session/` in the page link; without one, the attempt
     * is settled by the webhook alone, and that is logged.
     */
    private function sessionIdFrom(Response $response, string $url): string
    {
        $id = $response->json('_id') ?? $response->json('sessionId') ?? $response->json('data._id');

        if (is_string($id) && $id !== '') {
            return $id;
        }

        if (preg_match('#/session/([^/?\#]+)#', $url, $match)) {
            return $match[1];
        }

        Log::warning('Kashier session id not found; its result cannot be checked, only its webhook settles it.');

        return '';
    }

    /**
     * R11, from a test-mode capture (2026-12-07): `data` is the session, its
     * `status` `PAID` once paid, and `history` its transactions, newest first.
     * The payment is the `pay` or `capture` entry Kashier names in
     * `targetTransactionId`, else the newest with a final status: the same
     * transaction id the webhook carries. Null while there is none.
     *
     * Only the fields an event needs are kept: `sourceOfFunds` also holds card
     * tokens and the holder's name, which are never stored.
     *
     * @return array<string, mixed>|null
     */
    private function transactionFrom(Response $response): ?array
    {
        $session = $response->json('data');
        $history = is_array($session) && is_array($session['history'] ?? null) ? $session['history'] : [];

        $final = array_values(array_filter($history, fn ($entry) => is_array($entry)
            && in_array(strtolower(self::scalar($entry['operation'] ?? null)), ['pay', 'capture'], true)
            && in_array(strtoupper(self::scalar($entry['status'] ?? null)), ['SUCCESS', 'FAILURE'], true)
            && self::scalar($entry['transactionId'] ?? null) !== ''));

        $target = self::scalar($session['targetTransactionId'] ?? null);
        $entry = collect($final)->first(fn (array $entry) => $target !== '' && self::scalar($entry['transactionId']) === $target) ?? ($final[0] ?? null);

        if ($entry === null) {
            return null;
        }

        $funds = is_array($entry['sourceOfFunds'] ?? null) ? $entry['sourceOfFunds'] : (is_array($session['sourceOfFunds'] ?? null) ? $session['sourceOfFunds'] : []);

        return [
            'event' => strtolower(self::scalar($entry['operation'])),
            'status' => $entry['status'],
            'transactionId' => $entry['transactionId'],
            'merchantOrderId' => $session['merchantOrderId'] ?? null,
            'amount' => $session['amount'] ?? null,
            'currency' => $session['currency'] ?? null,
            'method' => $entry['method'] ?? $session['method'] ?? null,
            'transactionResponseCode' => $entry['transactionResponseCode'] ?? null,
            'transactionResponseMessage' => $entry['transactionResponseMessage'] ?? null,
            'card' => ['cardBrand' => $funds['cardBrand'] ?? null, 'maskedCard' => $funds['maskedCard'] ?? null],
        ];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, string $action): Response
    {
        try {
            return $call(Http::timeout(10)->acceptJson());
        } catch (ConnectionException) {
            Log::warning("Kashier {$action} failed: provider unreachable.");

            throw new GatewayUnavailable;
        }
    }

    private function providerError(string $action, Response $response): never
    {
        Log::warning("Kashier {$action} failed.", [
            'status' => $response->status(),
            'message' => mb_substr((string) ($response->json('message') ?? $response->json('error.message') ?? ''), 0, 200),
        ]);

        throw new GatewayUnavailable;
    }

    private function assertAvailable(): void
    {
        if (! $this->available()) {
            throw new OnlinePaymentUnavailable;
        }
    }

    private function baseUrl(): string
    {
        return $this->setting('mode') === 'live' ? 'https://api.kashier.io' : 'https://test-api.kashier.io';
    }

    /**
     * Our webhook, from APP_URL. Kashier refuses a session naming one that is
     * not public ("must point to a public address"), so locally it is left
     * out and the payment is found by the status check instead.
     */
    private function webhookUrl(): ?string
    {
        $url = Uri::of(rtrim((string) config('app.url'), '/').'/api/billing/webhooks/kashier');
        $host = strtolower((string) $url->host());

        if ($url->scheme() !== 'https' || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true) || str_ends_with($host, '.localhost')) {
            return null;
        }

        return (string) $url;
    }

    private function setting(string $key): mixed
    {
        return config("billing.gateway.kashier.{$key}");
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
