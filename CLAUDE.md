# CLAUDE.md

Guidance for Claude Code (and any AI assistant) working in this repository.

## Project

Multi-tenant hospitality backend: hotels, guests, rooms, reservations, stays,
activities, bookings, sales, staff tasks, a WhatsApp AI concierge, and
AI-generated insights/recommendations.

PHP 8.4 · Laravel 13 · PostgreSQL + `pgvector` · `laravel/ai` · Sanctum · Pest 4.
JSON API only — there is no Blade UI to maintain (`resources/` is a stock skeleton).

## Commands

```bash
composer dev                                                       # serve + queue listener + vite
docker compose -f .postgres/compose.yaml up -d                     # Postgres with pgvector (required)
php artisan migrate --seed
php artisan test tests/Feature/<Module> --parallel --processes=4   # after each edit (one module)
php artisan test tests/Feature/<A> tests/Feature/<B>               # after an edit touching several modules (serial; parallel accepts one path)
composer test                                                      # full parallel run with the invariant tests, before a commit
php artisan test --filter=SomeTest                                 # one test
./vendor/bin/pint                                                  # run before every commit
php artisan eval:run / eval:compare                                # AI agent evaluations: real model calls, costs money, never part of composer test (docs/ai-evaluation.md)
```

Tests run against a **real Postgres** database (`Hospitality_Ecosystem_testing`,
settings in `phpunit.xml`), never SQLite — pgvector columns and Postgres-specific
SQL are used. Start the container before running the suite.

## Architecture

### Tenancy — read this before touching any query

Every tenant-owned model uses `App\Concerns\BelongsToHotel`, which adds a global
`hotel` scope and stamps `hotel_id` on create. The scope is driven by
`App\Support\Tenancy\TenantContext`, populated per request by the `tenant`
middleware (`ResolveTenant`).

- `hotelIds() === null` means **unrestricted** (super admin, or no context at all).
  A super admin's own token never reaches a hotel route (spec 028, `no_super_admin`),
  so for them it matters only on `routes/superadmin.php`, `GET /user` and logout.
  They reach a hotel's data only by impersonating one of its users.
- `hotelIds() === []` means **restricted to zero hotels** and must match nothing.
  Never collapse these two — `!== null` is the correct check, not truthiness.
- Code without an HTTP request (queue jobs, webhooks, schedulers) must opt in
  explicitly via `TenantContext::runForHotel()` or `TenantContext::withoutScope()`.
  Use the escape hatches deliberately; never to make a failing isolation test pass.
- `tests/TestCase.php` resets `TenantContext` between tests because it is
  process-static. Keep it that way.
- **An admin's request works in one hotel** (spec 025): the one named by
  `X-Hotel-Id`, or their default. The `hotel_choice` middleware (`UseChosenHotel`)
  narrows the scope to it and sets the in-memory `$user->hotel` relation, never the
  stored `hotel_id`. So `$user->hotel` and `resolveHotel()` mean "the hotel this
  request works in"; read `hotel_id` only for the stored home hotel. Employees keep
  their whole scope and their home hotel. Only `GET /api/hotel`, the hotel's own
  record (`HotelPolicy`, through `accessibleHotelIds()`), logout and the WhatsApp
  device routes reach further.
- An account owner (`group_role` set, `User::isOwner()`) reaches every hotel of
  the account; any other user reaches their home and member hotels.

### Access control — staff roles and permissions

What a user may do is decided by `App\Enums\Permission`, not by their role name:

- `admin` holds every permission. An `employee` holds what their
  staff role (`App\Models\StaffRole`, one per employee, per hotel) grants, or
  `Permission::employeeDefaults()` when they have no role. See `User::permissions()`.
  `super_admin` is reported with every permission by login and `GET /user`, but
  nothing uses it: their own token is refused on every hotel route before any
  policy runs. Never add a super admin bypass to a policy or a hotel controller
  (constitution IV, v3.0.0).
- Policies check `$this->allows($user, Permission::X, $record)` from
  `App\Policies\Concerns\ChecksPermissions`, which is the permission **plus** the
  same-hotel check against `$user->hotel`, the hotel the request works in. Never
  write `isAdmin()` / `isEmployee()` in a policy for a hotel resource.
- Admins are managed by the account owner alone: only the owner creates,
  promotes, edits or deletes another admin on the hotel routes (`UserPolicy`,
  `UserController`); a super admin does it through `/api/superadmin/users`.
  An account has at most one owner, enforced by the
  `users_one_owner_per_account` index.

**Every new module or resource must add its permissions alongside the existing
ones.** When adding one:

1. Add cases to `App\Enums\Permission`, grouped with the others:
   `<resource>.view`, `.create`, `.update`, `.delete`, plus one case per extra
   action (like `bookings.update_status` or `sales.void`). Only add
   the cases the resource actually has endpoints for.
2. Gate every policy ability, and any authorization check outside a policy, with
   those cases through `allows()`. Abilities that must never happen (like editing a
   sale) stay a hard `return false`.
3. Decide whether employees without a role should get any of them. Normally they
   don't: only add a case to `employeeDefaults()` on purpose, and explain why there.
4. Leave a resource out of the enum only if it must stay admin-only whatever a
   role grants (users, staff roles, the hotel record, account settings including
   the credit budget and the two-factor rule, AI advisor, credits). Anything that
   could let an employee raise their own access belongs in that group. The one
   exception is `hotels.view`, which lists an employee's hotels as a short record
   with no settings. Hotel settings sections (spec 039) do have permissions
   (`<section>_settings.view|update`): none of them can raise anyone's access.
5. Add its endpoints to the permission reference in
   `docs/staff-roles-api-documentation.md` and to the dataset in
   `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`.

`GET /api/permissions` reads the enum, so the frontend's role editor picks up new
permissions without a separate change.

### Request flow

```
api.key  →  auth:sanctum  →  throttle:api  →  tenant  →  not_suspended  →  hotel_choice  →  no_super_admin  →  subscription_active  →  (policy authorize)  →  controller
```

Middleware aliases are registered in `bootstrap/app.php`. Cross-account
super-admin reporting lives in `routes/superadmin.php`, which is registered in
`bootstrap/app.php` with the same stack **plus `super_admin`** and the
`api/superadmin` prefix — the guard is applied to the whole file on purpose, so a
new route there cannot be left unprotected. Do not put tenant-facing endpoints
in that file, and do not wrap its routes in their own group. The tenant group in
`routes/api.php` refuses a super admin's own token (`no_super_admin`, before
route-model binding); only `POST /logout` and `GET /user` opt out, and
`SuperAdminDeniedOnTenantRoutesTest` fails by name for any other route that does.

`subscription_active` (spec 034) answers `402` to every write of an account whose
subscription is read-only (an unpaid, expired trial). A write route that must keep
working then opts out with `withoutMiddleware('subscription_active')` and is listed
in `SubscriptionRouteInventoryTest`, which fails by name otherwise. AI is stopped for
the same accounts in `AiCostContext::for()`: every AI caller catches
`AiRefusedException`, the parent of the spend-ceiling, subscription and
credits refusals.

AI credits (spec 035): every cost-driver meter event is debited inside
`MeteringService::record()`, at the rate `MeterFeature::creditRateKey()` names, so a
new metered AI feature costs credits with no change at its call site. The 0-credit
check is in `AiCostContext::for()` (outermost context only) and, for hotel-started
WhatsApp sends, in `ProactiveGuardrails`; `CreditsNeverBlockTest` fails by name if
anything else reads the balance. Only `App\Services\Billing\CreditLedger` writes the
credit tables, under the account's balance row lock.

Payments (spec 036): every payment, whether from the gateway webhook (the owner's checkout)
or a super admin, goes through `SubscriptionPayments::confirmPaid()`, which writes
the `payments` row and lifts grace or billing suspension in the same transaction. Only
`App\Services\Billing\BillingStanding` moves a subscription into or out of `grace` and
`billing_suspended`; `billing_suspended` is a read-only state like `expired`, and never
touches the manual `suspended_*` columns. Provider-specific code lives only in a driver
behind `App\Contracts\Billing\PaymentGateway` (`none` by default, `fake` for tests).
The owner pays every order by hand on the provider's checkout page: the platform never
charges on its own and stores no card or provider token.
`POST /api/billing/webhooks/{provider}` sits outside `api.key` on purpose: the provider's
signature is its only proof.

Staff notices (spec 037): every notice kind is a case of `App\Enums\NotificationKind`
(recipient permission, channels, mandatory email). Recipients come only from
`App\Services\Notifications\NotificationRecipients` (permission holders in the hotel,
then admins, then the owner), never from `Hotel::admins()` or a role check. A notice
class uses `RoutedByKind` (or `ChannelsByKind` alone for billing), which applies each
user's email preference and rechecks permission and hotel when it is sent. Send through
`StaffNotices::deliver()`, which keeps one notice per event and user
(`notification_receipts`) and never lets a failed send break the change. A new kind
needs a `NotificationKind` case, `lang/en` and `lang/ar` texts, and a row in
`docs/notifications-api-documentation.md`.

Booking updates (spec 048): what a guest is told about their activity booking is recorded only
through `App\Services\Bookings\BookingUpdates`, inside the transaction that changes the booking,
and sent by `SendBookingUpdateJob`. The hotel's WhatsApp and email switches never act as each
other's fallback. Only `BookingService` decides whether a chat booking is confirmed or waits for
staff (`Booking::isAwaitingApproval()`); a waiting booking never expires. An email address typed
in chat (`guests.email_from_chat`) never identifies a guest.

Currencies (spec 052): a hotel's `Hotel::currencies()` is the only list of what it takes money in,
checked by the writers (`ReservationCreator`, `SaleService`, the importers); a record keeps the one it
has, activities and bookings never take one, and no total adds two currencies together.

Sales (spec 049): a sale is money the hotel received, written only by
`App\Services\Sales\SaleService` and never edited or deleted, only voided once with a reason. A booking
is paid when it has a sale that is not voided (`Booking::isPaid()`, one at most by a partial unique
index); never store that on the booking, and never let payment and booking status change each other.
Who was in a room at a past moment comes from `App\Support\Stays\RoomOccupancy`, never from
`stays.room_id`, which a room move overwrites. A reservation is paid in parts (spec 051), each a `rooms`
sale; `App\Support\Sales\ReservationBalance` is the only place that works out its balance.

Imports (spec 055): rooms, activities and sales come in through `/api/imports`, from any spreadsheet. A kind is a
`KindImport` in `app/Support/Import/Kinds/` (fields, check, write) and a case of `ImportKind`; `ImportRunner` does the rest, whole
file or nothing, in `RunImportJob`. A kind's `write()` records its own one event. A new import is a new kind, never a fixed
template or a flow of its own. Reservations keep their older import (it saves valid rows alone); the column matching is shared.

A super admin can act as a hotel user for up to 30 minutes (spec 027), and since
spec 028 this is the only way into a hotel's screens. A session is
a token of that user with an `impersonator_id`, so the stack above applies unchanged.
`App\Support\Impersonation\CurrentImpersonation` is the only check for whether a
request is one. `EventLogger::write()` then records the super admin as actor, with
the user in `context.impersonated_user_id`. `User` refuses writes and new tokens during
a session wherever they come from. The `not_impersonating` middleware gives the same
answer before route-model binding: add it to any new route that creates a credential
or edits a user. A model a session can write is audited (see "Activity log").

### Activity log

`event_log` is the one record of what happened (spec 050), read at `GET /api/event-log` (admins
only, through `EventLogPolicy::browse()`, never a permission) and per record at
`/api/history/{type}/{id}`. Only `App\Support\Audit\EventLogger` builds a row; rows are never updated
or deleted. To record a model, use `RecordsEvents` (or `RecordsHotelSideEvents` when the platform
also writes it) and define `eventLoggedAttributes()`, `eventNameOnlyAttributes()` for secrets and
long text, `eventHiddenFields()` for text the AI or a guest wrote, and `eventLogName()`; add its slug
to `HistorySubjects` (`RecordedTypesTest` names a missing one). Platform events (spec 054) are written only by
`EventLogger::recordPlatform()`, and by `recordSignIn()` for a super admin: both set `is_platform` and the account concerned, and
only those rows are read at `GET /api/superadmin/event-log`. A new kind of platform subject needs a slug in
`HistorySubjects::PLATFORM_ONLY` and an `eventLogName()`. Never put a password, token, message
text or cost in a row.

### Layers

| Directory | Role |
| --- | --- |
| `app/Http/Controllers` | Thin: authorize, validate, delegate, return `apiResponse()`. Grouped by module in the same folders as `tests/Feature/` (`Core/`, `Rooms/`, `Reservations/`…), plus `Auth/`, `Superadmin/` and shared `Concerns/` |
| `app/Http/Requests` | Validation; `Generic/` holds the shared index/store/update rules |
| `app/Http/Resources` | Every response body goes through a Resource |
| `app/Services` | Business logic with more than one caller (bookings, sales, stays, metering, AI cost, billing) |
| `app/Jobs` | Queued/scheduled work; schedule entries live in `routes/console.php` |
| `app/Policies` | Per-model authorization, called via `$this->authorize(...)`; checks `Permission` cases through `ChecksPermissions` |
| `app/Support` | Framework-adjacent helpers (tenancy, audit, knowledge, request rules) |
| `app/Enums` | Backed enums for every status/type/channel column — add one rather than a string literal |

### Conventions

- **Settings** (spec 039): every section and field is declared in
  `App\Support\Settings\SettingsCatalog`. Read a hotel's or an account's values
  only through `HotelSettings::for()` / `AccountSettings::for()` (account value, then
  the hotel's own, for inheritable fields), and write them only through
  `App\Services\Settings\SettingsWriter`, which validates, audits
  (`settings_updated`) and runs the section's handler. Never read the `settings`
  JSON of `hotels` or `hotel_groups` directly.
- **Responses**: always `apiResponse(string $message, int $code, mixed $body)`
  from `app/Helpers/Helper.php`. It unwraps Resources and returns
  `{ message, code, body }`. Do not hand-roll `response()->json()` in controllers.
  `Superadmin\ImpersonationController` passes a plain array too, as login does for a
  token, and so does `Core\HotelSetupController` for its wizard bodies (catalog,
  recommendation, preview, apply summary), which are not models; its setup state
  goes through `HotelSetupResource`. Cross-account report endpoints with no model to wrap (`Superadmin\UsageController`,
  `AiCostController`, `DashboardController`, and `AccountCreditController`'s reconciliation and
  accounts-by-balance reports, and `BillingOverdueController`) pass plain arrays and use no Resource,
  and `Superadmin\DashboardController` adds cost to the usage section itself, because
  `CostVisibilityTest` keeps cost out of `app/Services/Reports/`.
- **Phone numbers** (spec 047): a guest's, user's or hotel's phone is saved only through the
  `App\Models\Concerns\SavesFullPhoneNumbers` trait on the model (`+` and the digits with the country
  code, or a `ValidationException` on that column), never by a request rule alone. Look a person up with
  `PhoneNormalizer::lookupDigits($typed, $hotel->phoneCountry())`, never `PhoneNumber::digits()` alone, or a
  number typed locally misses the saved one. `PhoneNumber::digits()` is for comparing digits only.
- **Languages** (spec 053, `docs/localization.md`): every sentence a user reads goes through `__()` with its Arabic in
  `lang/ar.json`, using that page's term list; `TranslationCompletenessTest` names a missing one. The request's language
  is `X-Locale`, never the user's saved one. A guest text always passes its language (`Locale::forGuest()`), text saved
  for the whole team uses `Locale::forHotel()`, and a job writing for one person runs in `Locale::as()`. Clients read
  `body.reason`, never a message. A new permission, recorded event or export column needs its name in
  `lang/{en,ar}/labels.php`.
- **Other helpers**: `resolveHotel()` (the hotel the request works in; a submitted
  `hotel_id` is never used), `invalidRelation()` (reject cross-tenant foreign keys),
  `unsetAttributes()` (strip client-supplied `hotel_id` before writing).
- **Models**: UUID primary keys (`HasUuids`, `$keyType = 'string'`,
  `$incrementing = false`), `SoftDeletes`, explicit `$fillable` and `$casts`,
  plus `Filterable` where the model is listed by an index endpoint. Billing
  records are the exception to `SoftDeletes`: orders, subscriptions, the credit
  ledger and payments (`Payment`, `PaymentAttempt`, `GatewayEvent`) are
  evidence and are never deleted, soft or otherwise; a correction is a new row
  (an adjustment order).
- **Index endpoints**: `GenericIndexRequest` + `GenericQuery::apply()` give
  filtering, search, sort (`-field` for desc) and pagination. Reuse it.
- **Queued jobs**: every job picks its lane in its constructor with
  `$this->onQueue(QueueLane::X->value)` (`realtime`, `default`, `ai-batch`,
  `imports`), keeps `$timeout` under 360 s, and runs hotel work inside
  `TenantContext::runForHotel()`. `QueueLaneTest` and `JobTenantIsolationTest`
  enforce this; a new lane needs a worker in `deploy/systemd/README.md` first.
- **Entry-point inventory**: a new tenant route, job, scheduled task or AI tool is
  either driven by the generic checks (`CrossTenantRouteTest`, `AiToolInventoryTest`)
  or listed in `tests/Inventory/` with the test that covers it.
  `EntryPointInventoryTest` names anything that is neither.
- **Migrations**: never edit a shipped migration — add a new one. Filenames in
  this repo use a `YYYY_MM_DD_NNNNNN_description.php` sequence.
- **Style**: Pint (Laravel preset) is the only formatter. Run it before committing.
- The `.cursor/skills/laravel-best-practices/rules/` directory holds the detailed
  per-topic conventions (eloquent, queries, jobs, validation, security, testing…).
  Consult it when a decision isn't settled by the code around you.

## Testing

- Pest, feature tests in `tests/Feature/<Module>/`, one file per controller or service, in its module's folder.
- Module folders (after an edit, run the folder that covers the feature you changed):

  | Folder | Covers |
  | --- | --- |
  | `Core/` | Hotels, users, accounts, tenancy, auth, staff roles, seeders, health checks, queue checks, alerts, event log |
  | `Rooms/` | Rooms, room types, availability |
  | `Reservations/` | Reservations, stays, check-in and check-out, room assignment, vouchers |
  | `Housekeeping/` | Housekeeping and maintenance |
  | `Tasks/` | Tasks, teams, task categories |
  | `Activities/` | Activities, bookings, cancellations |
  | `Concierge/` | WhatsApp, guests, guest memory, guest requests, escalation |
  | `Recommendations/` | Recommendations, pitching, proactive messages, outcomes |
  | `Knowledge/` | Knowledge base, documents, retrieval |
  | `AiPlatform/` | AI cost, usage metering, admin advisor and its tools, insights |
  | `Billing/` | Plans, subscriptions, trial, orders, margin revenue, AI credits, top-ups, credit notices |
  | `Finance/` | Sales |
  | `ImportExport/` | Reservation import, data export |
  | `Superadmin/` | `/api/superadmin` |
  | `Invariants/` | The invariant tests — not a module; runs in the full run only |

- `evals/cases/` holds AI evaluation cases (spec 040), not Pest tests: they run only through
  `php artisan eval:run`. The harness's own tests are `AiPlatform/Eval*Test.php`. A change to an
  agent's instructions or tools is measured with `eval:compare` against `evals/baselines/`.

- Test loop:
  - After an edit, run the module run for the folder whose feature you changed.
  - If the changed file serves more than one module, or you are unsure: search
    `tests/Feature` for the class name and run every folder that mentions it, or
    run `composer test`.
  - If you changed shared test setup (`tests/Pest.php`, `tests/TestCase.php`,
    `phpunit.xml`, `composer.json`/`composer.lock`, `config/`, `bootstrap/`,
    `database/`), run `composer test` instead of a module run.
  - A run that reports zero tests is a failure, not a pass (usually a wrong folder name).
  - If a test run stops with the cached-config message, run `php artisan config:clear`
    and rerun. Never delete the guard.
  - New test files go in their module's folder; never directly under `tests/Feature/`.
  - Run one test run at a time on this machine. Parallel runs share the worker
    databases (`Hospitality_Ecosystem_testing_test_<n>`), so two runs at once
    rebuild each other's schemas and fail with "relation does not exist".
- `uses(RefreshDatabase::class)` per file; `tests/Pest.php` does **not** apply it globally.
- Set the API key in `beforeEach`: `putenv('API_KEY=test-api-key')` +
  `config(['app.api_key' => 'test-api-key'])`, then send `X-API-KEY` on requests.
- Shared fixtures go in file-local helper functions (see `TaskControllerTest.php`)
  or in `tests/Pest.php` when more than one file needs them.
- Only `UserFactory` exists; other models are built with `Model::create([...])`.
- Any new tenant-scoped feature needs a test proving another hotel cannot see it —
  `tests/Feature/Invariants/TenantIsolationTest.php` is the pattern.
- Any new permission needs a test showing an employee is allowed with it and gets
  `403` without it — add the endpoint to the dataset in
  `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`.

## Documentation

Every API change updates the matching `docs/<resource>-api-documentation.md`.
A new or changed permission also updates the permission reference in
`docs/staff-roles-api-documentation.md`.
Breaking changes are additionally summarized in `docs/latest-changes-<date>.md`.
The roadmap lives in `docs/AI_Hospitality_Ecosystem_Implementation_Plan_v1_0.md`
(it supersedes the PGRIP Phase 2 plan). Project principles: `.specify/memory/constitution.md`.

## Frontend

The frontend is a separate repository, `D:\ecosystem-frontend`. A session in this repository
**never edits it**: no code, no git commands that change it. Reading it is fine.

- Hand the work over with the `frontend-apply-changes` skill. It writes the handoff in
  `doc/backend-handoff/` there, the only folder this session may write, and sends it to a frontend session.
- A spec's `tasks.md` never lists frontend files to edit. It has one frontend task: run that skill after the
  backend is finished. The screens go in `specs/<spec>/frontend-changes.md`, which the skill reads.
- If an older task list or plan says to edit frontend files, hand those items over instead.
- A frontend problem found while checking the result goes back to the frontend session.

## Git

- Do **not** add yourself as a co-author. No `Co-Authored-By:` trailer, no
  "Generated with Claude Code" line, no 🤖 attribution in commit messages or
  pull request descriptions. Commits are authored by the repository owner only.
- Commit or push only when asked.
- Conventional-ish subject lines (`feat:`, `fix:`, `refactor:`) matching the
  existing history.
- Run `./vendor/bin/pint` and `composer test` before proposing a commit.
- Fix failures inside the changed module and rerun.
- Report failures outside it instead of editing unrelated code.
- Never edit an invariant test only to make it pass.
- If Postgres is not reachable, stop and tell the user.

## Secrets

`.env` and `phpunit.xml` contain local credentials — never copy their values into
code, docs, commit messages, or anything leaving the machine. `API_KEY`,
`WHATSAPP_VERIFY_TOKEN`, and `WHATSAPP_APP_SECRET` are required for the API and
webhook to function; read them through `config()`, never `env()` outside config files.
