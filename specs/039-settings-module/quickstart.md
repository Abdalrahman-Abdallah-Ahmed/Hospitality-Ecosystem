# Quickstart: validating spec 039

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d      # hospitality-postgres, with pgvector
composer install                                    # P4 adds pragmarx/google2fa (--ignore-platform-req=php if needed)
php artisan migrate                                 # M1–M6 (data-model.md)
```

## Test runs

Run one module at a time on this machine, because parallel runs share worker databases.

| After changing | Run |
|---|---|
| Settings catalogue, writer, hotel and account sections, permissions, personal settings, security | `php artisan test tests/Feature/Core --parallel --processes=4` |
| Daily cap, holding message, persona, handoff team | `php artisan test tests/Feature/Concierge --parallel --processes=4` |
| Proactive deferral at the cap or limit | `php artisan test tests/Feature/Recommendations --parallel --processes=4` |
| Hotel credit limit, alert levels | `php artisan test tests/Feature/Billing --parallel --processes=4` |
| Automatic voucher email | `php artisan test tests/Feature/Reservations --parallel --processes=4` |
| Anything in `tests/Pest.php`, `TestCase`, `config/`, migrations, before a commit | `composer test` (includes `Invariants/`) |

A run that reports zero tests is a failure.

## Scenarios

Each scenario names the spec acceptance scenario it proves. The test file is in brackets.

### P1: structure and inheritance [`Core/HotelSettingsControllerTest`, `Core/AccountSettingsControllerTest`]

1. The owner patches account `general.branding.primary_color`. A hotel with no override reads
   it with `source: account`; the hotel patches it and reads `hotel`; a reset returns
   `account` (US1 1–4).
2. The owner changes the account `default_currency`. Existing hotels keep theirs, and a hotel
   created afterwards gets the new value (US1 5).
3. An employee with `operations_settings.view` only gets 403 on `PATCH …/operations`, and
   nothing changes (US1 6).
4. An admin who is not the owner gets 403 on `PATCH /api/settings/account/general` and 200 on
   `GET` (US1 7).
5. Every write leaves one `settings_updated` event with level, section and from/to (US1 8).
6. An admin of hotel A with `X-Hotel-Id` of hotel B gets the existing scope refusal. Isolation
   is added to `Invariants/TenantIsolationTest` (US1 9).
7. `PUT /api/hotel/{id}` with `proactive_settings` gets a 422 naming the AI concierge
   section (FR-007).

### P2: AI concierge, credit budget, invoice, vouchers [`Concierge/DailyAiMessageCapTest`, `Concierge/ConciergePersonaTest`, `Billing/HotelCreditBudgetTest`, `Reservations/VoucherAutoSendTest`]

8. With a cap of 10, the 8th guest reply sends one `ai_cap.near` to the hotel's admins and
   the owner only, even with a staff role holding every permission (US2 3).
9. At 10 replies:
   - The next inbound guest message makes no AI call (the fake agent asserts it was not
     prompted) and no meter event or credit debit.
   - It sends the holding message once, opens or appends one escalation, and sends one
     `ai_cap.reached`.
   - A second message that day is `THROTTLED` with no reply (US2 5).
10. A due proactive message at the cap is deferred with `hotel_daily_cap` to the next local
    day. `travelTo` the next local day, and the concierge replies again (US2 4, 6).
11. With the cap lowered below today's count, the next message is refused (US2 7).
12. With persona `Layla`, formal, `["en","ar"]` and an Arabic guest, the instructions contain
    the persona block and the Arabic rule (US2 8, a prompt assertion with no live model).
13. With working hours 08:00–22:00, a guest escalation at 23:00 hotel time gets a reply, the
    tool result carries `after_hours_message`, and the task is assigned to the handoff team
    (US2 9).
14. With an invoice `next_number` of 0, the request gets a 422 (US2 10).
15. With a hotel limit of 1,000 credits, debits to 800 send one `credit_limit.near`. At 1,000,
    the inbound message gets the holding message, proactive is skipped with
    `hotel_credit_limit`, the advisor and insights are refused with
    `HotelCreditLimitReachedException`, and another hotel of the account still replies. The
    owner raises the limit and the next message replies (US2 11–13).
16. With alert levels `[50, 90]`, the credit notice is sent at 50% and at 90%, once each per
    period (US2 14).
17. With auto-send on:
    - Confirming a reservation queues one voucher email with key `auto-confirmation`.
    - Re-confirming queues nothing.
    - An imported confirmed reservation queues nothing.
    - With auto-send off, nothing is queued (US2 15).

### P3: notifications and language [`Core/NotificationSettingsTest`, `Core/StaffLanguageTest`]

18. `task.completed` turned off for hotel A: completing a task delivers nothing in A, and
    hotel B still gets it (US3 1).
19. `PATCH` turning off `billing.standing`, or its email, gets a 422 (US3 2).
20. With the hotel email default off and no user choice, the notice is in-app only. With the
    user's choice on, it is also emailed (US3 3).
21. With quiet hours 22:00–07:00, at 23:00 hotel time a `task.assigned` goes in-app with no
    mail, ever. `guest.escalated` and `ai_cap.reached` are mailed (US3 4–5).
22. An employee without `notification_settings.update` gets 403 on the hotel section and 200
    on `PATCH /api/settings/me` (US3 6).
23. A user with `locale: ar` gets the notice's database `title` and mail subject in Arabic. A
    user with no choice in an `en` hotel gets English (US3 7).

### P4: security [`Core/PasswordChangeTest`, `Core/SessionManagementTest`, `Core/TwoFactorTest`, `Core/LoginAlertTest`]

24. A wrong current password gets a 422 and the hash is unchanged. With `sign_out_others`,
    the other tokens fail with 401 and the current token works (US4 1–2).
25. With three tokens listed and one revoked, only that one fails. `last_ip` is updated by the
    listener (US4 3).
26. With two-factor on:
    - Login returns a challenge.
    - The right code issues a token.
    - A recovery code works once and gets a 422 the second time.
    - The 6th wrong code on a challenge gets a 422 for an expired challenge (US4 4, FR-043).
27. When the owner requires two-factor, an admin without it gets an enrollment-only token.
    `GET /api/reservation` gets a 403 `two_factor_enrollment_required`. After confirming, the
    returned token works. The owner is held to the rule too (US4 5).
28. The second device sends `account.login_alert` and a known device sends none. The first
    login ever sends none (US4 6).
29. An impersonation token gets 403 on every security route before binding (US4 7). These
    routes are added to the `not_impersonating` coverage.
30. With a read-only account, password change and session revoke still work. The routes are
    listed in `SubscriptionRouteInventoryTest` (FR-042).

## Inventories and invariants to update

- `Invariants/PermissionAuthorizationResourcesTest`: the 12 permissions and their endpoints.
- `Invariants/TenantIsolationTest`: hotel settings of another hotel.
- `Invariants/CreditsNeverBlockTest`: unchanged. The hotel limit reads `credit_entries`
  through `Services/Billing/HotelCreditBudget`, not `CreditBalances`.
- `SubscriptionRouteInventoryTest`: the personal and security writes that opt out.
- `SuperAdminDeniedOnTenantRoutesTest`: no new opt-outs.
- `tests/Inventory/`: the new routes (if not covered by `CrossTenantRouteTest`) and the
  `TokenAuthenticated` listener.

## Docs

- New `docs/settings-api-documentation.md` (from contracts/settings-api.md).
- `docs/staff-roles-api-documentation.md`: the permissions.
- `docs/notifications-api-documentation.md`: the 6 kinds and the hotel kind settings.
- `docs/hotel-api-documentation.md`: the removed fields.
- `docs/user-management-api-documentation.md`: two-factor reset, `locale`.
- `docs/latest-changes-2026-12-09.md`: the breaking change and the login response.
- CLAUDE.md access-control rule 4: narrow "hotel settings" to "the hotel record and account
  settings" (research R3).
