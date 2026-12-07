# Quickstart: validating Kashier Payment Sessions (spec 038)

## Prerequisites

- Postgres is up: `docker compose -f .postgres/compose.yaml up -d`.
- For the automated checks, no Kashier account is needed. Kashier is faked over HTTP with
  recorded fixtures (`tests/Fixtures/Kashier/`).
- For the manual walkthrough, you need a Kashier **test-mode** merchant. Get its merchant id,
  secret key and payment API key from the Kashier dashboard. Also add a dashboard webhook,
  test mode, pointing at a public URL for `/api/billing/webhooks/kashier`.

## Automated checks

```bash
php artisan test tests/Feature/Billing --parallel --processes=4
composer test      # before commit: also runs the invariants (entry points, jobs, lanes)
```

Expected results:

| Area | What the tests prove |
| --- | --- |
| Driver contract (`PaymentGatewayContractTest`) | `none`, `fake` and `kashier` all pass the shared cases |
| Kashier session (`KashierGatewayTest`) | Request body per research R3: attempt id as `order`, no `saveCard`, `retrieveSavedCard` false, 2-decimal amount, `display` from locale. Session id read from the response. Non-2xx → `503 payment_provider_unavailable` |
| Kashier webhook (`KashierWebhookTest`) | Signed success pays once across 3 replays. Wrong signature → `400`, nothing stored. Unsigned `amount` → `400`. Amount mismatch → `mismatch`. `PENDING` → attempt still pending. Refund → stored, alerted, no state change. Test-mode key vs live-mode key → refused |
| Open session (`OrderCheckoutTest`) | A second `/pay` while open → `200 reused: true`, no HTTP call. After expiry → a new attempt, and the old one stays `pending` |
| Status check (`PaymentAttemptStatusTest`) | `GET payment-attempts/{id}` on a pending attempt whose fixture says success → `succeeded`, order paid. A webhook for the same transaction afterwards is a no-op. Another account's attempt → `404`. Employee → `403` |
| Refresh job (`RefreshPendingPaymentAttemptsJobTest`) | Pending attempts are checked. Past `expires_at + 24 h` → `abandoned`. A later success still pays. Runs on the `default` lane |
| Secrets (`KashierSecretsTest`) | No configured key value appears in `gateway_events.payload`, any response, or the log |

## Manual walkthrough (test mode)

1. Set `BILLING_GATEWAY_DRIVER=kashier`, `KASHIER_MODE=test`, the three `KASHIER_*` keys, and
   `BILLING_GATEWAY_RETURN_URL` (the frontend's billing page, `http://localhost:3000/billing`). Then run `composer dev`.
2. As the owner of a trial account with a pending first order, call
   `POST /api/subscription/orders/{order}/pay`. Expect `201` with a
   `https://payments.kashier.io/session/…` URL.
3. Open the URL. Pay with Visa `4508750015741019`, expiry `06/25`, CVV `100`, and pass the
   3DS challenge.
4. You land on the return URL with `?attempt=<id>`. Call
   `GET /api/subscription/payment-attempts/{id}`. Within seconds it shows `succeeded`, and
   `GET /api/subscription` shows `active`.
5. Repeat with expiry `05/25` (declined). The attempt shows `failed` with Kashier's reason,
   and `/pay` opens a new session.
6. Start `/pay` twice without paying. The second call answers `200 reused: true` with the
   same URL.
7. Refund the first payment in the Kashier dashboard. A `refunded` gateway event appears in
   the super-admin account view, and a platform alert is sent. The order stays paid.
8. Capture the real responses from steps 2–5 into `tests/Fixtures/Kashier/` (with keys and
   card data removed), and tick off research R11.
