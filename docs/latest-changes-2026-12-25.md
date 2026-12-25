# Latest changes: 2026-12-25

## Sales replace the transactions ledger (spec 049)

The ledger was never switched on and was too complex to use. A simple list of sales takes its place:
add a sale, mark a booking as paid, import a POS file, void a mistake, and see totals by category.
Full reference: [sales-api-documentation.md](sales-api-documentation.md).

Sales are **off by default**. Until `FEATURE_SALES=true` is set, the only visible change is the
removal of the old fields and endpoints.

### Breaking changes

1. **`/api/transaction` is gone** (list, detail, import, reverse). Use `/api/sales`.
2. **`FEATURE_TRANSACTIONS` is no longer read.** The switch is `FEATURE_SALES`.
3. **Hotel**: `transactions_enabled` is now `sales_enabled`.
4. **Permissions**: `transactions.view`, `.import` and `.reverse` are gone. The new ones are
   `sales.view`, `sales.add` and `sales.void`. Roles are not converted: grant them again.
5. **Booking, stay and guest** bodies no longer have `transactions`.
6. **History**: the type `transaction` is now `sale`; events are `sale.created`, `sale.voided` and
   `hotel.sales_imported`.
7. **The `transactions` table is dropped** by the migration, without converting its rows.

### New

- `GET /api/sales`, `GET /api/sales/summary`, `GET /api/sales/{id}`, `POST /api/sales`,
  `GET /api/sales/stay-options`, `POST /api/sales/{id}/void`, `GET /api/sales/import/template`,
  `POST /api/sales/import`, `POST /api/booking/{id}/pay`.
- Bookings carry `paid`, `can_be_paid` and, with `sales.view`, `sale_id`, only while sales are on.

### Not breaking

- Conversion analytics keeps `settlement_rate`, `settled_value` and `settled_value_by_currency`. They
  now count sales that are not voided, so a cancelled payment no longer counts as paid.
- The usage code `transaction_rows_imported` keeps its name; its label is "Sale rows imported".

## One activity log (spec 050)

**Breaking**

- `GET /api/ai-activity` is **removed**. Use `GET /api/event-log?actor_kind=ai_agent`
  ([documentation](event-log-api-documentation.md)). `category`/`agent`/`tool` became
  `ai_category`/`ai_agent`/`ai_tool`, `acted_for_id` became `actor_id`, `target_type` became
  `subject_type`, and `changes_count` is gone.
- Only **hotel admins** can read the new log. Employees with `history.view` keep record history but
  lose the AI activity list.

**Added**

- `GET /api/event-log` and `GET /api/event-log/filters`.

**Deploying**: stop the queue workers before `migrate`, and start them after. A worker still running
the old code writes to `ai_activities`, which the migration removes.
- Now recorded: users, teams, task and activity categories, hotel policies, the hotel record,
  sign-ins, sign-outs, failed sign-ins and registrations. Account-wide settings appear in every hotel
  of the account.
