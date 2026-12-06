<?php

namespace App\Services\Billing\Gateway\Drivers;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventType;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\CheckoutSession;
use App\Services\Billing\Gateway\GatewayEventData;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An in-process provider for tests and local walkthroughs (spec 036, R1).
 * Opens fake checkout pages, and event() builds a webhook request signed with
 * HMAC-SHA256 the way a real provider would. Refused in production by
 * PaymentGateways.
 */
class FakeGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** @var list<string> currencies the fake refuses */
    private static array $unsupported = [];

    public static function reset(): void
    {
        self::$unsupported = [];
    }

    public static function refuseCurrency(string $currency): void
    {
        self::$unsupported[] = strtoupper($currency);
    }

    /**
     * A signed webhook: the body to post and its headers.
     *
     * @param  array<string, mixed>  $fields  order_id, attempt_id, account_id, amount_minor, currency, reference, failure_reason, id
     * @return array{0: string, 1: array<string, string>}
     */
    public static function event(GatewayEventType $type, array $fields = []): array
    {
        $body = json_encode(['id' => $fields['id'] ?? 'evt_'.Str::random(16), 'type' => $type->value, ...$fields], JSON_THROW_ON_ERROR);

        return [$body, [self::SIGNATURE_HEADER => self::sign($body), 'Content-Type' => 'application/json']];
    }

    public static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, (string) config('billing.gateway.fake.secret'));
    }

    public function name(): string
    {
        return 'fake';
    }

    public function available(): bool
    {
        return true;
    }

    public function supportsCurrency(string $currency): bool
    {
        return ! in_array(strtoupper($currency), self::$unsupported, true);
    }

    public function checkout(Order $order, PaymentAttempt $attempt, string $returnUrl): CheckoutSession
    {
        return new CheckoutSession("https://fake-gateway.test/checkout/{$attempt->id}", 'fake_cs_'.$attempt->id, now()->addHour());
    }

    public function parseWebhook(Request $request): GatewayEventData
    {
        $body = $request->getContent();
        $signature = (string) $request->header(self::SIGNATURE_HEADER);

        if ($signature === '' || ! hash_equals(self::sign($body), $signature)) {
            throw new InvalidGatewaySignature('Fake gateway signature does not verify.');
        }

        $data = json_decode($body, true);

        if (! is_array($data) || ! isset($data['id'], $data['type'])) {
            throw new InvalidGatewaySignature('Fake gateway event is malformed.');
        }

        return new GatewayEventData(
            providerEventId: (string) $data['id'],
            type: GatewayEventType::tryFrom((string) $data['type']) ?? GatewayEventType::OTHER,
            orderId: $data['order_id'] ?? null,
            attemptId: $data['attempt_id'] ?? null,
            accountId: $data['account_id'] ?? null,
            amountMinor: isset($data['amount_minor']) ? (int) $data['amount_minor'] : null,
            currency: $data['currency'] ?? null,
            providerReference: $data['reference'] ?? null,
            failureReason: $data['failure_reason'] ?? null,
            payload: $data,
        );
    }

    public function receiptUrl(Payment $payment): ?string
    {
        return "https://fake-gateway.test/receipts/{$payment->reference}";
    }
}
