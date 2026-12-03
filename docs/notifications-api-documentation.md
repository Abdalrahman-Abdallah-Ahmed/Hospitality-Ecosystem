# Notifications API Documentation

The signed-in user's in-app notifications (spec 035). Every user sees only their own. The first kind is the AI credit notice (`credits.threshold`); later kinds use the same shape.

All endpoints sit under `/api`, behind the usual hotel route stack, for any signed-in hotel user.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/notifications` | Own notifications, newest first |
| POST | `/notifications/{id}/read` | Mark one read |
| POST | `/notifications/read-all` | Mark all read |

Marking read works for a read-only (expired) account. During impersonation, listing works and marking read is `403`, so a support session never clears a user's unread notifications.

### GET /notifications → 200

Query: `unread` (`1` for unread only), `page`, `per_page` (max 100).

```json
{
  "data": [
    {
      "id": "…",
      "type": "credits.threshold",
      "title": "80% of your AI credits are used",
      "body": "Your account has used 80% of the AI credits available this period…",
      "data": { "threshold": 80, "balance": 700, "account_id": "…" },
      "read_at": null,
      "created_at": "2026-12-02T09:14:00+00:00"
    }
  ],
  "meta": { "unread_count": 3, "current_page": 1, "per_page": 15, "total": 9 }
}
```

`credits.threshold` data: `threshold` is `80` (80 % of the period's credits used) or `100` (no credits left; optional AI has stopped).

### POST /notifications/{id}/read → 200

Body: the notification with `read_at` set. Another user's id is `404`.

### POST /notifications/read-all → 200

`body: null`. Read the list again for the new unread count.
