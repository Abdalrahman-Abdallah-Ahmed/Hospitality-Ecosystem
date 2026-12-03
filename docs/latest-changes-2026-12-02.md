# Latest changes — 2026-12-02

## AI credits (spec 035)

AI now spends credits. Each account has one balance, shared by its hotels, filled by the trial, each paid period, upgrades, top-up packs and a one-time onboarding allowance per hotel for knowledge indexing. Details: [credits-api-documentation.md](credits-api-documentation.md).

### Breaking: the advisor answers `402 credits_exhausted` at 0 credits

`POST /api/ai-advisor/chat` with no credits left:

```json
{
  "message": "Your account is out of AI credits. The owner can buy a top-up or change plan.",
  "code": 402,
  "body": { "reason": "credits_exhausted" }
}
```

`402` already means `subscription_inactive` (a read-only account's write, spec 034). **Clients must branch on `body.reason`**: `credits_exhausted` leads to the credits screen and top-ups; `subscription_inactive` leads to choosing a plan. The daily spend ceiling still answers `503`.

### New outcomes at 0 credits

| Where | New value |
| --- | --- |
| Knowledge documents | `failure_code: "credits_exhausted"` (reindex once credits are back) |
| Proactive messages | skip `reason: "credits_exhausted"` |
| Guest memory extractions | `last_error: "credits_exhausted"`, retried the next day; final status `skipped_credits_exhausted` |
| AI activity | refused runs with `reason: "credits_exhausted"` |
| WhatsApp guests | a fixed reply at most once a day (English or Arabic) and an escalation task with every message |
| Orders | new `kind: "topup"` with a `topup: { name, credits, validity_months }` object and no lines |

Nothing else is refused for credits: reservations, stays, bookings, tasks, rooms, housekeeping, imports and exports keep working at any balance.

### Removed: `GET /api/usage` (2026-12-03)

The hotel-facing usage report is gone. Hotel admins read their AI use as credits on the credits screens (`GET /api/credits`, `/api/credits/usage`, `/api/credits/entries`), so they no longer see two sets of numbers for the same activity. The admin advisor's `usage` report now returns credits too (balance, grants, credits used per AI action and per hotel; credits only). `GET /api/superadmin/usage` is unchanged.

### New endpoints

- Hotel: `GET /api/credits`, `GET /api/credits/entries`, `GET /api/credits/usage`, `GET /api/topup-packs`, `POST /api/subscription/topups` (owner).
- Every user: `GET /api/notifications`, `POST /api/notifications/{id}/read`, `POST /api/notifications/read-all` ([notifications-api-documentation.md](notifications-api-documentation.md)). The owner and the account's admins get a notice at 80 % used and at 0, by email and in this list.
- Super admin: `GET /api/superadmin/credits/accounts`, `GET /api/superadmin/accounts/{account}/credits`, `…/credits/entries`, `POST …/credits/adjustments`, `GET …/credits/reconciliation` ([superadmin-billing-api-documentation.md](superadmin-billing-api-documentation.md)).
