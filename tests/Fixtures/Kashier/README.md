# Kashier fixtures (spec 038)

Documented shape, to be replaced by scrubbed test-mode captures (research R11).

Built from Kashier's documented webhook payload (developers.kashier.io/docs/webhooks/payloads).
`create-session*.json` and `session-payment-*.json` are assumptions: Kashier documents only
`sessionUrl` for the first and nothing for the second. Tests overwrite `merchantOrderId`,
`amount` and `currency` per case and sign the payload themselves.

Still open for the test-mode check:

1. Create-session response fields (`_id`? `sessionUrl`) and error shape.
2. `GET /v3/payment/sessions/{id}/payment` response, with and without a result.
3. Whether `order` accepts a 36-character UUID.
4. Whether `failureRedirect: true` returns failed payments to `merchantRedirect`.
5. Whether the webhook reply `{"message":"Received.","code":200,"body":null}` counts as acknowledged
   (Kashier's docs ask for no body).
6. Whether a dashboard refund also reaches the per-session `serverWebhook`.

When capturing: remove keys, signatures, card holder names and emails.
