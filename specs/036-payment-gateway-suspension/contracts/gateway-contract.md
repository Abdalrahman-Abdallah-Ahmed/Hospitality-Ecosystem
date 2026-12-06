# Contract: `PaymentGateway` (internal)

The interface a provider driver implements. Nothing outside a driver and its config may name
a provider-specific field (FR-001). Value objects are plain readonly classes in
`App\Services\Billing\Gateway\`.

```text
interface PaymentGateway
    name(): string
    supportsCurrency(string $currency): bool
    checkout(Order $order, PaymentAttempt $attempt, string $returnUrl): CheckoutSession
    setupMethod(HotelGroup $account, string $returnUrl): CheckoutSession
    charge(Order $order, PaymentMethod $method, PaymentAttempt $attempt): ChargeResult
    detachMethod(PaymentMethod $method): void
    parseWebhook(Request $request): GatewayEventData      # throws InvalidGatewaySignature
    receiptUrl(Payment $payment): ?string
```

| Value object | Fields |
| --- | --- |
| `CheckoutSession` | `url`, `providerSessionId`, `expiresAt` |
| `ChargeResult` | `status` (`succeeded` / `failed` / `pending`), `providerReference`, `failureReason` |
| `GatewayEventData` | `providerEventId`, `type` (`GatewayEventType`), `orderId`, `attemptId`, `accountId`, `amountMinor`, `currency`, `providerReference`, `method` (brand, last four, expiry, token), `failureReason`, `payload` |

## Rules every driver follows

1. The platform's order id and attempt id are sent to the provider as references, and come
   back in `GatewayEventData`; events are matched by them, never by provider session ids alone.
2. `parseWebhook` verifies the signature before reading anything else, and throws
   `InvalidGatewaySignature` on any doubt.
3. Amounts are integer minor units in the order's currency; a driver never rounds.
4. A driver throws `GatewayUnavailable` for network or provider errors (the caller answers
   `503 payment_provider_unavailable`; an automatic charge that throws is recorded as a
   `failed` attempt, which counts as the one try).
5. No driver writes to the database. Recording attempts, events and payments is the
   platform's job.

## Drivers

| Driver | Where | Behaviour |
| --- | --- | --- |
| `none` (default) | `NullGateway` | `supportsCurrency` false; every action throws `OnlinePaymentUnavailable`; webhook route `404` |
| `fake` | `FakeGateway` | outcomes set per test (`FakeGateway::willSucceed()`, `willFail($reason)`, `willStayPending()`); `FakeGateway::event($type, …)` builds a signed request; HMAC-SHA256 with `billing.gateway.fake.secret`; refused in `production` |

A future real driver is added with `PaymentGateways::extend('<name>', …)` and a config entry;
it must pass the shared driver contract tests.
