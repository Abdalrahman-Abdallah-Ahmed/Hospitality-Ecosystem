# WhatsApp Device API Documentation

> **Language (spec 053):** `message` and `errors` follow the `X-Locale` header; codes and data never change. See [localization.md](localization.md).

This document describes the WhatsApp device APIs that Claude or another external client can use to connect and pair a WhatsApp device with a hotel owner account.

## Purpose

This flow has two steps:

1. An authenticated user calls `POST /api/connect` to generate a temporary pairing token.
2. Claude or the external device service calls `POST /api/pair` with that token and the WhatsApp device data.

## Base URL

All endpoints below are defined in `routes/api.php`, so they are served under:

`/api`

Examples:

- `POST /api/connect`
- `POST /api/pair`

## Required Headers

### 1. API Key

Both endpoints are inside the `api.key` middleware group.

Send this header on every request:

```http
X-API-KEY: {your_api_key}
```

Notes:

- The backend checks the configured `API_KEY` (read through config, so it keeps working after `php artisan optimize`).
- If no key is configured, requests are allowed without this header **only** in a `local` or `testing` environment. In any other environment an unset key rejects every request.
- If the key is missing or wrong, the API returns HTTP `401`:

```json
{
  "message": "Invalid API key."
}
```

### 2. JSON Headers

Send:

```http
Content-Type: application/json
Accept: application/json
```

### 3. Bearer Token for `/connect`

`/api/connect` is protected by `auth:sanctum`, so it requires a logged-in user token:

```http
Authorization: Bearer {login_token}
```

`/api/pair` does not use `auth:sanctum`, but it still requires `X-API-KEY` and a valid pairing token in the request body.

## Response Format

Successful custom API responses use this structure:

```json
{
  "message": "Some message",
  "code": 200,
  "body": {}
}
```

Notes:

- `message`: human-readable message
- `code`: repeated HTTP status code
- `body`: actual payload, or `null`

## 1. Generate Pairing Token

Creates a token that Claude or the external device service can use to pair a WhatsApp device to the current authenticated user.

### Endpoint

`POST /api/connect`

### Authentication

Required:

- `X-API-KEY: {your_api_key}`
- `Authorization: Bearer {login_token}`

### Request Body

No body is required.

### Success Response

HTTP `200 OK`

```json
{
  "message": "WhatsApp device token created successfully.",
  "code": 200,
  "body": {
    "token": "2|exampleWhatsAppDeviceToken"
  }
}
```

### Frontend / Claude Note

- This token is a **pairing code**, not a login token. It should be passed to the pairing endpoint as the `token` field, or sent as a WhatsApp message to the hotel number.
- It **expires 15 minutes** after it is issued. Call `/api/connect` again for a fresh one.
- It is **single use**: it is deleted as soon as a device is paired with it.
- It is **not an API credential**. Sending it as `Authorization: Bearer …` returns `401` on every authenticated route.
- Conversely, a normal login token is rejected by `/api/pair` (`Invalid token.`).

### Super Admins

A super admin's own token gets `403` `Super admins use /api/superadmin.` on `POST /api/connect`, `GET /api/check-paired` and `GET`/`DELETE /api/whatsapp-device` (spec 028): a device belongs to a hotel user's home hotel, and a super admin has none.

### While Impersonating

`POST /api/connect` returns `403` to a super admin's [impersonation token](superadmin-impersonation-api-documentation.md), so a session can't pair a device.

---

## 2. Pair WhatsApp Device

Pairs a WhatsApp device to the user who owns the pairing token.

### Endpoint

`POST /api/pair`

### Authentication

Required:

- `X-API-KEY: {your_api_key}`

This endpoint does not require a bearer token in the header. Instead, it requires a pairing token in the JSON body.

### Request Body

```json
{
  "phone_number": "+201000000000",
  "token": "2|exampleWhatsAppDeviceToken",
  "wa_user_id": "whatsapp-user-123"
}
```

### Validation Rules

- `phone_number`: required. Send it in any common format — `+20 115 179 3758`, `20-115-179-3758` and `201151793758` are all accepted. The server strips everything but digits, and the result must be **7–15 digits including the country code**. It is stored digits-only, which is also the format Meta's webhook uses.
- `token`: required, string
- `wa_user_id`: required, string

### Success Response

HTTP `201 Created`

```json
{
  "message": "WhatsApp device paired successfully.",
  "code": 201,
  "body": {
    "id": 1,
    "user_id": 12,
    "phone_number": "201000000000",
    "hotel_id": "550e8400-e29b-41d4-a716-446655440000",
    "wa_user_id": "whatsapp-user-123",
    "status": "active",
    "created_at": "2026-07-23T12:00:00.000000Z",
    "updated_at": "2026-07-23T12:00:00.000000Z"
  }
}
```

Notes:

- The API stores the new device with `status = "active"`.
- `wa_user_id` must be unique in the database.
- The created record belongs to the user identified by the pairing token.

## Business Rules in Pairing

The pairing endpoint applies these checks:

1. The provided `token` must be an unexpired pairing code issued by `/api/connect` (a login token, an expired code, or an already-redeemed code counts as invalid).
2. The token must belong to a valid user.
3. That user must be associated with a hotel.
4. That user must not already have a paired WhatsApp device.

If any of these checks fail, the API returns an error instead of creating a device. On success the pairing code is revoked.

On success, a user whose profile has no `phone_number` gets the paired number, saved as `+<digits>` (*added 2026-12-11*). An existing profile number is never changed, and the fill is skipped (the pairing still succeeds) when another user already holds that number.

`POST /api/pair` is rate limited to 10 requests per minute per IP. Over the limit it returns HTTP `429` with a `Retry-After` header.

## What Unpairs a Device

A device is unpaired, and any unredeemed pairing code stops working, when:

- a super admin revokes the user's access (`POST /api/superadmin/users/{user}/revoke-tokens`);
- the user completes a password reset (`POST /api/reset-password`);
- the user unpairs it themselves (`DELETE /api/whatsapp-device`).

The Admin Advisor then stops answering that number, which gets the "not yet paired" reply until the user pairs again.

## Inbound Messages (Meta Webhook)

`POST /api/whatsapp` receives Meta's webhook. Clients never call it, but its behaviour affects what users see in WhatsApp:

- **Every message from a known sender is answered.** Meta can batch several messages (across entries and changes) into one call. Each one is handled separately.
- **Unknown numbers get no reply** (*changed 2026-10-06*). A number that matches no guest and no staff member is stored with status `ignored`, and nothing else happens: no agent runs, no reply is sent, and nothing is written to any hotel. It used to get a fixed "we couldn't recognize this number" reply. Each message is handled in this order: redelivery check, rate limit, pairing token, sender recognition. A pairing token is therefore still accepted from a number the system doesn't know yet.
- **Redeliveries are ignored.** Each message is stored by Meta's message id (`wamid`) in `whatsapp_inbound_messages`. When Meta resends a message it has already delivered, the resend is acknowledged and dropped, so the agent never runs twice for one message.
- **Per-sender rate limit.** One phone number may send `WHATSAPP_INBOUND_PER_MINUTE` messages per minute (default 10). The first message over the limit gets one "please wait a minute" reply — only when the sender is a known guest or staff member. The rest of that minute is dropped unanswered and stored with status `throttled`.
- **Sender recognition compares digits.** A user or guest phone number saved as `+20 115 179 3758` matches Meta's `201151793758`. Admin recognition and pairing now agree on this.
- **A paired admin is recognised by their device** (*changed 2026-12-11*). An admin with an `active` paired device is recognised by the device's number, whatever their profile `phone_number` says, so pairing alone is enough to start talking to the Admin Advisor. Before, recognition used only the profile phone, and an admin whose profile had no number or a different one was stored as `ignored` after pairing. An inactive device doesn't count; an employee's device is still not recognised.
- **A number that is a guest at several hotels** is routed to the stay the guest is most likely writing about: the hotel where they are in-house now, then their next arrival, then their most recent past stay. A number with no reservations goes to the most recently created guest.
- **One message per sender at a time.** A second message from the same number waits until the first has been answered, so replies arrive in order and the conversation history stays consistent.
- **Replies are generated once.** If sending the reply fails, the stored reply is resent with backoff instead of asking the model again. If the agent itself fails, the sender gets an apology instead of silence. The turn is not retried, because its tools may already have created bookings or tasks.
- **Guests hear back about their requests** (*added 2026-10-06*). When staff complete a guest's service, maintenance or room-change request, or decide a booking cancellation request, the guest is sent a fixed message. It goes on WhatsApp if the guest wrote to this number within the last 24 hours, and by email otherwise (WhatsApp does not allow free-form messages outside that window). See `guest_notice_*` in [task-management-api-documentation.md](task-management-api-documentation.md).
- **Spend ceiling.** Guest-driven AI spend stops at `AI_COST_GUEST_CEILING_SHARE` (default 60%) of the account's daily ceiling, and the guest is told the concierge is unavailable. Staff advisor and scheduled insights continue up to the full ceiling.

## 3. Check Pairing Status

Reports whether a phone number has a paired WhatsApp device. The dashboard polls this after showing a pairing code.

### Endpoint

`GET /api/check-paired?phone_number={phone_number}`

### Authentication

Required (changed 2026-09-13 — this endpoint used to need only the API key):

- `X-API-KEY: {your_api_key}`
- `Authorization: Bearer {login_token}`

### Phone Number Format

Send the number however the person typed it — `+`, spaces, dashes and brackets are fine, so `+20 115 179 3758` works as-is (URL-encode it in the query string). The server keeps only the digits, which must be **7–15 digits including the country code**. A number typed without its country code (e.g. `01151793758`) is read with the **country of the caller's hotel** (*changed spec 047*), so it finds the device or user saved as `201151793758`; at a hotel with no country it is a different number and will not match. Anything else returns `422` on `phone_number`. `POST /api/pair` is unchanged: its number comes from WhatsApp and must be the full number.

### Scope

Only devices and users belonging to the caller's own hotel(s) are considered. A phone number that belongs to another hotel reports as not paired, with `user_name` and `user_role` both `null`.

### Responses

| HTTP | `message` | `body` |
| --- | --- | --- |
| `200` | `User has a paired WhatsApp device.` | `{ paired: true, device }` |
| `202` | `User has a paired WhatsApp device, but it is not active.` | `{ paired: true, device }` |
| `201` | `User not paired.` | `{ paired: false, user_role, user_name }` — the user fields are `null` when no user in your hotel(s) has that number |
| `401` | `Unauthenticated.` | Missing or invalid bearer token |
| `422` | Validation error | `phone_number` missing, or not 7–15 digits once formatting is stripped |

## 4. Get Your Own Device

Reports the signed-in user's own device, for a screen that has no phone number to ask about. Unlike check-paired, it finds the device by the user, not by a number, so a device paired under a different number than the user's profile still shows.

### Endpoint

`GET /api/whatsapp-device`

### Authentication

- `X-API-KEY: {your_api_key}`
- `Authorization: Bearer {login_token}`

### Responses

Always `200` for a signed-in user. Check `body.paired` and `body.device.status`.

```json
{
  "message": "User has a paired WhatsApp device.",
  "code": 200,
  "body": {
    "paired": true,
    "device": {
      "id": 7,
      "user_id": "01a0...",
      "hotel_id": "01a1...",
      "phone_number": "201151793758",
      "wa_user_id": "EG.1586110233134033",
      "status": "active",
      "created_at": "2026-11-08T12:00:00.000000Z",
      "updated_at": "2026-11-08T12:00:00.000000Z"
    }
  }
}
```

With no device, `message` is `User not paired.` and `body` is `{ "paired": false, "device": null }`.

`X-Hotel-Id` is ignored, because a device stays in the user's home hotel. It works when the user's default hotel is suspended and they have another. With a super admin's [impersonation token](superadmin-impersonation-api-documentation.md) it returns the impersonated user's device.

## 5. Unpair Your Own Device

Removes the signed-in user's own device and voids any pairing code they haven't used, so a lost phone or an old number can be cut off. They can then pair again. Their login tokens stay. It's recorded as `user.whatsapp_device_unpaired`.

### Endpoint

`DELETE /api/whatsapp-device`

### Responses

`200` with `body: { "paired": false, "device": null }`, also when there was nothing to unpair.

`403` to a super admin's [impersonation token](superadmin-impersonation-api-documentation.md), and the usual suspended `403` when the user has no active hotel left. `X-Hotel-Id` is ignored.

## Error Cases

### Invalid Pairing Token

HTTP `401 Unauthorized`

```json
{
  "message": "Invalid token.",
  "code": 401,
  "body": null
}
```

### User Has No Hotel

HTTP `400 Bad Request`

```json
{
  "message": "User is not associated with any hotel.",
  "code": 400,
  "body": null
}
```

### User Already Has a Paired Device

HTTP `400 Bad Request`

```json
{
  "message": "User already has a paired WhatsApp device.",
  "code": 400,
  "body": null
}
```

### Validation Error

For missing or invalid input, Laravel returns HTTP `422 Unprocessable Entity`.

Typical example:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "token": [
      "The token field is required."
    ],
    "phone_number": [
      "The phone number field is required."
    ]
  }
}
```

Important note:

- Validation errors are not wrapped in the custom `message/code/body` format.
- Field errors should be read from the `errors` object.

## Suggested Integration Flow for Claude

### If Claude is helping an authenticated user inside your app

1. User logs in and gets a normal auth token from `/api/login`
2. App calls `POST /api/connect` with that bearer token
3. App receives a WhatsApp pairing token
4. Claude or the external service calls `POST /api/pair`
5. Device becomes linked to the user's hotel account

### If Claude is acting as the pairing client

Claude needs:

- the server base URL
- the `X-API-KEY`
- the pairing `token` returned by `/api/connect`
- the device `phone_number`
- the device `wa_user_id`

Claude should then send a single `POST /api/pair` request.

## Example cURL Requests

### Generate Pairing Token

```bash
curl -X POST http://your-domain.com/api/connect \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -H "Authorization: Bearer USER_LOGIN_TOKEN"
```

### Pair Device

```bash
curl -X POST http://your-domain.com/api/pair \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: YOUR_API_KEY" \
  -d '{
    "phone_number": "+201000000000",
    "token": "2|exampleWhatsAppDeviceToken",
    "wa_user_id": "whatsapp-user-123"
  }'
```

## Suspended Hotels

When a hotel or its account is [suspended](superadmin-accounts-api-documentation.md#suspending-a-customer), no AI runs for its messages. In order:

1. An unpaired admin gets the usual not-paired reply.
2. A guest's STOP, or other opt-out or opt-in keyword, is applied and confirmed as usual.
3. The first other message in 24 hours, per hotel and phone number, gets a fixed reply: "Sorry, I can't answer messages right now. Please contact the hotel directly for assistance." A guest whose language is Arabic gets it in Arabic. Admins get English.
4. Later messages are stored with status `throttled`, and get no reply.

The WhatsApp advisor can't choose a hotel, so an admin follows their default hotel. If it's suspended, they get the fixed reply even with other active hotels, and use the dashboard for those.

Pairing isn't gated: a code issued before the suspension still pairs a device, which then only gets the fixed reply.

## Summary for Claude

- Call `POST /api/connect` as an authenticated user to generate a WhatsApp pairing token — it expires in 15 minutes and works once
- Call `POST /api/pair` with `phone_number`, `token`, and `wa_user_id`
- Call `GET /api/check-paired` with a bearer token to poll pairing status
- Always send `X-API-KEY` if the backend server uses `API_KEY`
- Expect `401` for an invalid token and `400` for business-rule failures
- On success, the device is created with `status = active`
