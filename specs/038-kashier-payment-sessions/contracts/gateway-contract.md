# Contract: `PaymentGateway` changes and the `kashier` driver (internal)

This builds on [spec 036's contract](../../036-payment-gateway-suspension/contracts/gateway-contract.md).
Every rule there still holds: platform references go out and come back, the signature is
checked first, amounts are integer minor units, `GatewayUnavailable` signals network or
provider errors, and drivers make no database writes.

## Interface change

```text
interface PaymentGateway
    name(): string
    available(): bool
    supportsCurrency(string $currency): bool
    checkout(Order $order, PaymentAttempt $attempt, string $returnUrl): CheckoutSession
    parseWebhook(Request $request): GatewayEventData            # throws InvalidGatewaySignature
    fetchResult(PaymentAttempt $attempt): ?GatewayEventData     # NEW: null = no final result yet
    receiptUrl(Payment $payment): ?string
```

`fetchResult` follows these rules:

- It returns the same `providerEventId` a webhook would give for the same transaction and
  status, so the two routes deduplicate.
- It throws `GatewayUnavailable` on network or provider errors. The caller keeps the attempt
  `pending` and tries again later.
- It never throws because the session does not exist. It returns `null`, and the abandon
  window ends the attempt.

| Driver | `fetchResult` |
| --- | --- |
| `none` | throws `OnlinePaymentUnavailable` |
| `fake` | returns what the test set with `FakeGateway::willReport(GatewayEventType, array $fields)`, `null` by default; `FakeGateway::reset()` clears it |
| `kashier` | `GET {base}/v3/payment/sessions/{provider_session_id}/payment` (research R7) |

## `kashier` driver

| Method | Behaviour |
| --- | --- |
| `name()` | `kashier` |
| `available()` | `merchant_id`, `secret_key` and `api_key` are set and `mode` ∈ {`test`, `live`}; otherwise false, with one warning logged |
| `supportsCurrency()` | `EGP`, `USD`, `GBP`, `EUR` |
| `checkout()` | `POST {base}/v3/payment/sessions` with the body in research R3. Returns `CheckoutSession(url: sessionUrl, providerSessionId, expiresAt: the expireAt sent)` |
| `parseWebhook()` | `x-kashier-signature` HMAC-SHA256 over the sorted `signatureKeys`, keyed with `api_key` (research R5). Refuses the event if `status`, `amount`, `currency` or `merchantOrderId` is unsigned. Maps it per the R5 table |
| `fetchResult()` | as above |
| `receiptUrl()` | `null` (Kashier documents no receipt link; the owner gets Kashier's own email receipt) |

`{base}` is `https://test-api.kashier.io` when `mode = test`, and `https://api.kashier.io`
when `mode = live`.

HTTP calls use a 10-second timeout and no automatic retry. A checkout retry is the owner
clicking again; a status-check retry is the next scheduled run.

## Shared driver tests

`PaymentGatewayContractTest` runs the shared cases over `none`, `fake` and `kashier`. Kashier
runs with `Http::fake()` serving the recorded fixtures in `tests/Fixtures/Kashier/`. The
shared cases:

- selection by config
- a checkout URL is returned
- a bad signature is refused
- an unknown event becomes `OTHER`
- `fetchResult` returns `null` while there is no result
