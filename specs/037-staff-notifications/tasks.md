---

description: "Task list for staff notifications: permission-based recipients, in-app delivery and new notices"
---

# Tasks: Staff Notifications

**Input**: Design documents from `specs/037-staff-notifications/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/notifications-api.md](contracts/notifications-api.md), [quickstart.md](quickstart.md)

**Tests**: Included. `CLAUDE.md` and the constitution require them; [quickstart.md](quickstart.md) lists the 16 scenarios they must prove.

**Organization**: By user story, in the spec's priority order. The catalogue enum, the two tables, the recipient resolver, the receipts service, the `RoutedByKind` trait and the inbox changes are foundational: every story sends through them.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: Can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: The user story in [spec.md](spec.md) this task belongs to

## Rules for every task

- Recipients come only from `App\Services\Notifications\NotificationRecipients` (research R2). Never `Hotel::admins()` directly, never `isAdmin()` as a recipient rule, never a super admin.
- Every new or changed notification class uses `App\Notifications\Concerns\RoutedByKind` (the three billing classes use `ChannelsByKind` only, T034) and names its `NotificationKind`. The trait supplies `via()`, `shouldSend()` (the delivery-time recheck) and the `toArray()` envelope (`title`, `body`, `hotel_id`, `link`). A class with its own `shouldSend()` calls the trait's check too.
- Every event-driven send goes through `NotificationReceipts::claim(kind, subject, users)` first and notifies only the users it returns (research R5 lists the subject per kind).
- Sends happen after commit: `$this->afterCommit()` in the notification constructor, or `DB::afterCommit()` at the call site. A notice never fails or delays the write that caused it.
- Queued notifications stay on the `default` lane: `QueueLaneTest` requires it for every notification, including `guest.escalated` and `guest.memory_request` (found during implementation; the `default` lane meets SC-002 under normal load). Set `public bool $deleteWhenMissingModels = true` when the class holds a model.
- Notice text lives in `lang/en/notifications.php` **and** `lang/ar/notifications.php` with identical keys. Every "add lang keys" step means both files. Text never contains guest conversation text, memory contents, card data or credentials (FR-010). Notices are sent in English until a user language setting exists.
- New jobs: lane in the constructor, `$timeout` under 360, hotel work inside `TenantContext::runForHotel()`, listed in `tests/Inventory/entry_points.php`.
- Controllers stay thin and return `apiResponse()` with Resources.
- Feature tests: `uses(RefreshDatabase::class)`, API key in `beforeEach` (`putenv('API_KEY=test-api-key')` + `config(['app.api_key' => 'test-api-key'])`), records built with `Model::create([...])`, `Notification::fake()` for recipients and channels, `$this->travelTo()` for time. Build an employee with a `StaffRole` granting exactly the permission under test, and one without it. Write each story's tests first and watch them fail.
- One test run at a time. Module run: `php artisan test tests/Feature/<Module> --parallel --processes=4`; several modules: serial paths. Zero tests reported is a failure.
- Never edit an invariant test only to make it pass. Commit only when asked.

---

## Phase 1: Setup

- [X] T001 Create and switch to branch `037-staff-notifications` from `main`, start Postgres (`docker compose -f .postgres/compose.yaml up -d`), and record a green baseline with `php artisan test tests/Feature/Core --parallel --processes=4`
- [X] T002 [P] Create `lang/en/notifications.php` and `lang/ar/notifications.php`, each an empty `return [];` array with a docblock naming spec 037 and the constitution's English-and-Arabic rule. Later tasks add each kind's `<kind>_title` / `<kind>_body` keys to **both** files (Arabic is a real translation, not a copy). Sending stays in the app locale (`en`)

---

## Phase 2: Foundational (blocks every story)

### Catalogue

- [X] T003 Create `app/Enums/NotificationKind.php`, a string-backed enum with exactly the 25 cases and values in [data-model.md](data-model.md) (`task.assigned` … `account.support_session`). Methods: `scope(): 'hotel'|'account'`, `permission(): ?Permission` (the `Permission` case in the table, null for named-person or account kinds), `channels(): array` (`['database','mail']`, `['database']` or `['mail']` per the table), `emailByDefault(): ?bool` (null when no `mail` channel; `false` only for `reservation.whatsapp_created`), `mandatory(): bool` (true only for `billing.trial_ending`, `billing.standing`, `billing.payment`, `credits.threshold`, `account.admin_changed`, `account.support_session`), `emailConfigurable(): bool` (has mail and not mandatory), `storedTypes(): array` (own value; `billing.standing` → `billing.` + every `BillingNoticeKind` value; `billing.payment` → every `billing.payment_<kind>` that `PaymentNotification` writes today), `static fromStoredType(string): ?self`, and `receivableBy(User $user): bool` (hotel kind with a permission: `$user->hasPermission()`; named-person hotel kinds: true for hotel users; `billing.*`/`credits.threshold`: owner or admin; `billing.trial_ending`/`billing.payment`/`billing.statement`: owner only; `account.admin_changed`: owner or admin; `account.access_changed`: employees; `account.support_session`: everyone)

### Migrations (dated `2026_12_06`; never edit a shipped one)

- [X] T004 [P] Create `database/migrations/2026_12_06_000001_create_notification_receipts_table.php`: `uuid id` PK, `string kind`, `string subject` (length 191), `foreignUuid user_id` constrained, cascade on delete, `timestamp created_at`, unique (`kind`, `subject`, `user_id`), index on `created_at`
- [X] T005 [P] Create `database/migrations/2026_12_06_000002_create_notification_preferences_table.php`: `uuid id` PK, `foreignUuid user_id` constrained, cascade on delete, `string kind`, `boolean email`, `timestamps`, unique (`user_id`, `kind`)
- [X] T006 [P] Create `database/migrations/2026_12_06_000003_add_created_at_index_to_notifications_table.php` adding an index on `notifications.created_at` (with `down()` dropping it)

### Models

- [X] T007 [P] Create `app/Models/NotificationReceipt.php`: `HasUuids`, `$timestamps = false`, `$fillable = ['kind','subject','user_id','created_at']`, casts `kind` → `NotificationKind`, `created_at` → datetime. Docblock: a delivery marker, never updated, pruned at 90 days, no `SoftDeletes`
- [X] T008 [P] Create `app/Models/NotificationPreference.php`: `HasUuids`, `$fillable = ['user_id','kind','email']`, casts `kind` → `NotificationKind`, `email` → boolean, `belongsTo(User::class)`. Docblock: a per-user setting, not hotel-owned, no `SoftDeletes` (plan, Complexity Tracking)
- [X] T009 Add to `app/Models/User.php`: `notificationPreferences(): HasMany`, and `wantsEmail(NotificationKind $kind): bool`. It returns false when the kind has no mail channel, true when mandatory, and otherwise the stored `email` or `emailByDefault()`. It reads the loaded relation, so a fan-out does not run one query per user

### Services

- [X] T010 Create `app/Services/Notifications/NotificationRecipients.php` (research R2), with these methods:
  - `holding(Permission $permission, string $hotelId, ?User $actor = null): Collection<User>`: users from `User::attachedToHotel([$hotelId])`, excluding `role = super_admin` and `refusedBySuspension()`, with `staffRole` and `notificationPreferences` eager-loaded, filtered by `hasPermission($permission)`, minus `$actor`.
  - `forKind(NotificationKind $kind, string $hotelId, ?User $actor = null): Collection<User>`: `holding()`. When that is empty it falls back to `Hotel::find($hotelId)->admins()` (same exclusions), then `AccountRecipients::owner($hotel->hotel_group_id)`, and logs `Log::warning('A notice had no eligible recipient; sent to the fallback.', ['kind' => …, 'hotel_id' => …, 'fallback' => 'admins'|'owner'|'none'])` (FR-004).
  - `person(?User $user, string $hotelId, ?User $actor = null): Collection<User>`: the user, only if not deleted, not suspended, not the actor, and `in_array($hotelId, $user->accessibleHotelIds() ?? [], true)` (FR-002).
  - `stillEligible(User $user, NotificationKind $kind, ?string $hotelId): bool`: used at delivery. For a hotel kind the user must still reach the hotel, and must still hold `permission()` when that is not null. For an account kind they must not be suspended or deleted.
- [X] T011 Create `app/Services/Notifications/NotificationReceipts.php` with `claim(NotificationKind $kind, string $subject, iterable $users): Collection<User>`. It `insertOrIgnore`s one `notification_receipts` row per user (`id` uuid, `created_at` now) and returns only the users whose row was inserted (FR-011). Insert per user, as `CreationNotificationService::notifyRecipients()` does, because `insertOrIgnore` reports a count, not which rows landed

### Notification trait

- [X] T012 Create two traits in `app/Notifications/Concerns/`:
  - `ChannelsByKind.php`: requires `kind(): NotificationKind`. Provides `via($notifiable)` (`kind()->channels()`, minus `mail` when `! $notifiable->wantsEmail(kind())`), `public int $tries = 3`, `public array $backoff = [10, 60]`, and `failed(Throwable $e)`, which logs `Log::warning('A notification could not be delivered.', ['kind' => …, 'exception' => class])` with no notice text (FR-012).
  - `RoutedByKind.php`: `use ChannelsByKind`, for every class except the billing ones. Each class implements `kind(): NotificationKind`, `hotelId(): ?string`, `title(): string`, `body(): string`, `link(): ?array` (`['resource' => 'tasks', 'id' => …]` or null) and `extra(): array`. The trait provides:
    - `shouldSend($notifiable, $channel)`: `app(NotificationRecipients::class)->stillEligible($notifiable, kind(), hotelId())`, named `routedShouldSend()` so a class can combine it with its own check.
    - `databaseType()`: `kind()->value`.
    - `toArray()`: `['title' => title(), 'body' => body(), 'hotel_id' => hotelId(), 'link' => link()] + extra()`.
    - `toMail()`: a default `MailMessage` with subject `title()`, greeting `Hello {$notifiable->name},`, line `body()`, and an action only when `link()` is set and a frontend URL is configured. Classes with a richer mail (`TaskMail`) override it.

### Inbox (contract: GET /notifications)

- [X] T013 Update `app/Http/Resources/Core/NotificationResource.php`: add `kind` (`NotificationKind::fromStoredType($this->type)?->value`), `hotel_id` and `link` taken from `data`, and remove `title`, `body`, `hotel_id` and `link` from the nested `data`. Item shape as in [contracts/notifications-api.md](contracts/notifications-api.md)
- [X] T014 Update `app/Http/Controllers/Core/NotificationController.php`. `index` validates `hotel_id` (`nullable|uuid`) and `kind` (`nullable`, `Rule::enum(NotificationKind::class)`). A shared private `visible(User $user, array $filters)` query on `$user->notifications()` keeps rows where `data->>'hotel_id'` is null or in `$user->accessibleHotelIds()`, then applies `data->>'hotel_id' = ?` and `type IN kind->storedTypes()`. Use the same query for the page, for `meta.unread_count` and for `readAll` (which accepts the same two filters). `read` stays as is
- [X] T015 [P] Extend `tests/Feature/Core/NotificationControllerTest.php`: items carry `kind`, `hotel_id` and `link`; `?kind=billing.standing` matches a stored `billing.grace_started` row; `?kind=nope` is 422; `?hotel_id=` filters; a row of a hotel the user no longer reaches is hidden from the list and from `unread_count`; account rows (`hotel_id` null) always show; `read-all?hotel_id=` marks only that hotel's rows

### Foundation tests

- [X] T016 [P] Create `tests/Feature/Core/NotificationRecipientsTest.php` covering `NotificationRecipients` and `NotificationReceipts` directly:
  - an employee whose role grants the permission is in; one without it is out;
  - an admin who reaches hotel A only through account ownership or a `hotel_user` membership is in, whatever hotel they last chose (`X-Hotel-Id`);
  - a role-less employee gets `Permission::employeeDefaults()`;
  - an admin of the account is in; an employee of hotel B is out for hotel A;
  - suspended, deleted and super admin users are out; the actor is out;
  - nobody eligible falls back to admins and then the owner, and logs the warning;
  - `stillEligible()` is false after the role loses the permission;
  - `claim()` twice returns the users once.

**Checkpoint**: Run `php artisan test tests/Feature/Core --parallel --processes=4` (tests migrate their own databases through `RefreshDatabase`). Never run `migrate:fresh` here. If the dev DB needs the new tables, run `php artisan migrate` after confirming `DB_DATABASE`.

---

## Phase 3: User Story 1 - Notices reach whoever can act on them (Priority: P1) 🎯 MVP

**Goal**: The existing permission-gated notices (E2, E3, E4, E5) go to permission holders, not to "admins".

**Independent Test**: A cancellation request reaches the employee with `bookings.update_status` and the admins, and not an employee without it (quickstart scenarios 1–3, 9).

### Tests for User Story 1

- [X] T017 [P] [US1] Update `tests/Feature/Activities/BookingCancellationRequestTest.php`:
  - an employee with `bookings.update_status` gets `BookingCancellationRequestedNotification` on `database` and `mail`; an employee without it gets nothing;
  - an employee holding it only in another hotel gets nothing;
  - removing the permission before the queued send stops delivery: assert `shouldSend()` returns false on the notification for that user;
  - with no eligible user and no admin, the owner gets it.
- [X] T018 [P] [US1] Update `tests/Feature/Reservations/CreationNotificationTest.php`:
  - `WhatsAppReservationCreatedNotification` goes to `reservations.view` holders, `database` only by default;
  - an AI-created task's `AiTaskCreatedNotification` goes to `tasks.update` holders;
  - the routing problem goes to `teams.update` holders, still once per hotel, day and cause.

### Implementation for User Story 1

- [X] T019 [US1] Refactor `app/Services/CreationNotificationService.php`. Inject `NotificationRecipients`; delete `admins()`. Use `forKind(NotificationKind::TASK_AI_CREATED, $task->hotel_id)` in `taskCreated()`, `forKind(BOOKING_CANCELLATION_REQUESTED, …)` in `bookingCancellationRequested()` (its "no admin" warning is replaced by the resolver's fallback log), `forKind(RESERVATION_WHATSAPP_CREATED, …)` in `whatsAppReservationCreated()`, and `forKind(TASK_ROUTING_PROBLEM, …)` in `routingProblem()`, which keeps its `Cache::add` per-day key. Wrap each send in `NotificationReceipts::claim()` with subjects `task:{id}`, `task:{id}`, `reservation:{id}` and `{hotelId}:{date}:{cause}` respectively
- [X] T020 [P] [US1] Convert `app/Notifications/AiTaskCreatedNotification.php` to `RoutedByKind` (`TASK_AI_CREATED`, `hotelId()` = task's hotel, `link()` = tasks/id). Keep its `TaskMail` body as `toMail()`. Add title and body keys to `lang/en/notifications.php`
- [X] T021 [P] [US1] Convert `app/Notifications/BookingCancellationRequestedNotification.php` to `RoutedByKind` (`BOOKING_CANCELLATION_REQUESTED`, link to tasks/id), keeping its mail content
- [X] T022 [P] [US1] Convert `app/Notifications/WhatsAppReservationCreatedNotification.php` to `RoutedByKind` (`RESERVATION_WHATSAPP_CREATED`, link to reservations/id), keeping its mail content
- [X] T023 [P] [US1] Convert `app/Notifications/HousekeepingRoutingNotification.php` to `RoutedByKind` (`TASK_ROUTING_PROBLEM`, link to tasks/id), keeping its mail content
- [X] T024 [US1] Run `php artisan test tests/Feature/Activities tests/Feature/Reservations tests/Feature/Housekeeping tests/Feature/Tasks` and fix failures in the changed code

**Checkpoint**: US1 is shippable. Permission-based recipients are live for every admin-only notice.

---

## Phase 4: User Story 2 - Guest needs a person (Priority: P1)

**Goal**: N1 to `conversations.view` holders and N2 to `guest_memories.delete` holders, at once, once per escalation.

**Independent Test**: An escalation notifies `conversations.view` holders on both channels. A repeat message sends nothing. A memory request goes to `guest_memories.delete` holders instead (quickstart 4–5).

### Tests for User Story 2

- [X] T025 [P] [US2] Create `tests/Feature/Concierge/GuestEscalationNoticeTest.php`:
  - a new escalation sends `GuestEscalatedNotification` to `conversations.view` holders (`database` + `mail`), and not `AiTaskCreatedNotification`;
  - a repeated escalation (open task reused) sends nothing more;
  - an escalation with `EscalationRequestType::FORGET_MEMORY` sends `GuestMemoryRequestNotification` to `guest_memories.delete` holders and no `GuestEscalatedNotification`;
  - another hotel's staff get nothing;
  - the body contains the guest's name and not the conversation text.

### Implementation for User Story 2

- [X] T026 [P] [US2] Create `app/Notifications/GuestEscalatedNotification.php` (`RoutedByKind`, `GUEST_ESCALATED`, default lane, holds the `Task`, `link()` tasks/id, `extra()` `['guest_id' => …]`, `deleteWhenMissingModels`). Body: "{guest name} asked for staff help at {hotel name}." Add lang keys
- [X] T027 [P] [US2] Create `app/Notifications/GuestMemoryRequestNotification.php` (`GUEST_MEMORY_REQUEST`, default lane, link to guests/{guest_id}). Body names the guest and whether they asked to see or to forget. Never include memory contents. Add lang keys
- [X] T028 [US2] Add `guestEscalated(Task $task, ?EscalationRequestType $type): void` to `app/Services/CreationNotificationService.php`. It sends the assignee notice through `notifyRecipients()`, then N1 or N2 through `forKind()` + `claim(kind, "escalation:{$task->id}", …)`. In `app/Services/GuestRequestService.php::escalate()`, replace `$this->notifications->taskCreated($task, createdByAi: true)` with `$this->notifications->guestEscalated($task, $requestType)` (pass `$requestType` into the transaction closure)
- [X] T029 [US2] Update `tests/Feature/Concierge/GuestEscalationTest.php` assertions that expected `AiTaskCreatedNotification` for escalations to expect the new classes, then run `php artisan test tests/Feature/Concierge --parallel --processes=4`

**Checkpoint**: US1 + US2 together are the MVP.

---

## Phase 5: User Story 3 - Existing staff notices also land in the inbox (Priority: P1)

**Goal**: E1 and E6 gain the inbox channel. E7's billing classes adopt their kinds, so they are mandatory and filterable.

**Independent Test**: A task assignment and a trial reminder each produce an inbox row and an email (quickstart, US3 scenarios).

### Tests for User Story 3

- [X] T030 [P] [US3] Update `tests/Feature/Tasks/TaskNotificationTest.php`: `TaskAssignedNotification::via()` is `['database','mail']`. The stored row has `type` `task.assigned`, `hotel_id` and a tasks `link`. A completed task still is not sent (`shouldSend` false). An assignee whose hotel access was removed is not sent
- [X] T031 [P] [US3] Update `tests/Feature/Billing/SubscriptionLifecycleJobTest.php`: `TrialEndingNotification` goes on `database` and `mail` and is stored as `billing.trial_ending` with `hotel_id` null. Credit, standing and payment notices still store their existing types, and `NotificationKind::fromStoredType()` resolves each one

### Implementation for User Story 3

- [X] T032 [P] [US3] Convert `app/Notifications/TaskAssignedNotification.php` to `RoutedByKind` (`TASK_ASSIGNED`, link tasks/id). `shouldSend()` = its status check **and** `routedShouldSend()`. Keep its `TaskMail` `toMail()`. Add lang keys for the inbox title and body ("New task: {title}")
- [X] T033 [P] [US3] Convert `app/Notifications/TrialEndingNotification.php` to `RoutedByKind` (`BILLING_TRIAL_ENDING`, `hotelId()` null), with title and body from its existing mail lines
- [X] T034 [P] [US3] Make `app/Notifications/BillingStandingNotification.php`, `PaymentNotification.php` and `CreditThresholdNotification.php` use `ChannelsByKind` only (not `RoutedByKind`, so no delivery-time hotel or suspension recheck blocks a billing notice), through a `kind()` method (`BILLING_STANDING`, `BILLING_PAYMENT`, `CREDITS_THRESHOLD`). **Keep** their own `databaseType()` and `toArray()` so stored types and data are unchanged; add `'hotel_id' => null, 'link' => null` to their `toArray()`. Recipients are unchanged (`AccountRecipients`)
- [X] T035 [US3] Run `php artisan test tests/Feature/Tasks tests/Feature/Billing` and fix failures in the changed code

---

## Phase 6: User Story 4 - Operational failures are surfaced (Priority: P2)

**Goal**: N3 overdue tasks, N4 import failed, N6 voucher email failed, N8 knowledge blocked by billing, and the N5 platform alert.

**Independent Test**: Each failure, triggered once, notifies the catalogue's recipients once (quickstart 6, 14).

### Tests for User Story 4

- [X] T036 [P] [US4] Create `tests/Feature/Tasks/TaskOverdueNoticeTest.php`:
  - a task with `due_date` an hour ago and status `pending` → `TaskOverdueNotification` to its assignee once, across two job runs;
  - at `due_date + 2h` still open → once to `tasks.update` holders;
  - a completed, cancelled or no-due-date task → nothing;
  - a changed `due_date` → can notify again;
  - another hotel's task is handled inside its own tenant.
- [X] T037 [P] [US4] Create `tests/Feature/ImportExport/ReservationImportNoticeTest.php` (N4 part): a failing prepare or write job sends `ReservationImportFailedNotification` to `uploaded_by` once, with the failure reason, on both channels; an uploader who lost access to the hotel gets nothing
- [X] T038 [P] [US4] Extend `tests/Feature/Reservations/VoucherEmailTest.php`: a request finished as `FAILED` sends `VoucherEmailFailedNotification` to `requested_by` and to `reservations.voucher_email` holders, once
- [X] T039 [P] [US4] Create `tests/Feature/Knowledge/KnowledgeDocumentNoticeTest.php` (N8 part): a document failing with `CREDITS_EXHAUSTED`, `SUBSCRIPTION_INACTIVE` or `USAGE_LIMIT_REACHED` sends `KnowledgeDocumentNoticeNotification` with kind `knowledge.blocked` to `uploaded_by` and `knowledge_documents.update` holders, on both channels
- [X] T040 [P] [US4] Add to `tests/Feature/Concierge/GuestEscalationNoticeTest.php`: a WhatsApp send answered with HTTP 401 (`Http::fake`) raises one platform alert (`PlatformAlertNotification` to the platform owner), with a second failure inside 60 minutes raising none. A 400 for one bad guest number raises none. No hotel user is notified

### Implementation for User Story 4

- [X] T041 [P] [US4] Create `app/Notifications/TaskOverdueNotification.php` (`TASK_OVERDUE`, holds `Task`, `deleteWhenMissingModels`). `shouldSend` = task still not completed or cancelled **and** `routedShouldSend()`. `extra()` `['due_date' => iso, 'stage' => 'assignee'|'supervisors']`. Add lang keys
- [X] T042 [US4] Create `app/Jobs/NotifyOverdueTasksJob.php`. Queue `QueueLane::DEFAULT`, `$timeout = 300`. Query `Task::withoutGlobalScope('hotel')` for status `pending`/`in_progress` with `due_date <= now()`, chunked and grouped by `hotel_id`. Each hotel runs inside `TenantContext::runForHotel()`:
  - Assignee stage: `CreationNotificationService` recipients (assignee or fan-out team), claimed with subject `task:{id}:due:{due_date->timestamp}:assignee`.
  - Supervisor stage, when `due_date <= now()->subHours(2)`: `forKind(TASK_OVERDUE, hotelId)`, minus the assignees, claimed with `…:supervisors`.

  Expose the recipients method of `CreationNotificationService` as public `taskRecipients(Task $task)`. Schedule it in `routes/console.php` with `->everyFifteenMinutes()->withoutOverlapping()`
- [X] T043 [P] [US4] Create `app/Notifications/ReservationImportNotification.php` covering `IMPORT_FAILED` and `IMPORT_COMPLETED` (kind passed in the constructor), holding the `ReservationImport`, link `reservation-imports/id`. `extra()` is `failure_reason` for failed and per-outcome `counts` for completed. Add lang keys
- [X] T044 [US4] In `app/Jobs/PrepareReservationImportJob.php::failed()` and `app/Jobs/WriteReservationImportJob.php::failed()`, after the import is marked failed, send `ReservationImportNotification(IMPORT_FAILED)` to `NotificationRecipients::person($import->uploader, $import->hotel_id)`, claimed with subject `import:{id}`
- [X] T045 [P] [US4] Create `app/Notifications/VoucherEmailFailedNotification.php` (`VOUCHER_EMAIL_FAILED`, holds the `VoucherEmailRequest`, link reservations/{reservation_id}). The body names the reservation, not the guest's email address. Add lang keys
- [X] T046 [US4] In `app/Jobs/SendReservationVoucherEmailJob.php`, wherever a request is finished as `VoucherEmailStatus::FAILED` (the `finish()` path and `failed()`), send `VoucherEmailFailedNotification` to `person(requester) ∪ forKind(VOUCHER_EMAIL_FAILED, hotelId)`, deduplicated by id, claimed with `voucher-email:{id}`
- [X] T047 [P] [US4] Create `app/Notifications/KnowledgeDocumentNoticeNotification.php` for `KNOWLEDGE_BLOCKED` / `KNOWLEDGE_FAILED` (kind chosen from the `KnowledgeDocumentFailure`: `CREDITS_EXHAUSTED`, `SUBSCRIPTION_INACTIVE` and `USAGE_LIMIT_REACHED` → blocked, else failed). Holds the `KnowledgeDocument`, link `knowledge-documents/id`, `extra()` `['failure' => code]`. Add lang keys
- [X] T048 [US4] In `app/Jobs/IndexKnowledgeDocumentJob.php`, after `failPermanently()` and in `failed()`, send `KnowledgeDocumentNoticeNotification` to `person(uploader) ∪ forKind(kind, hotelId)`, claimed with `knowledge:{documentId}:{failure}`. Only blocked documents are sent in this story; failed (N10) is enabled in T064
- [X] T049 [US4] In `app/Services/WhatsAppMessageService.php::send()`, before throwing on failure, when the response status is 401 or 403 or `error.code` is 190, call `PlatformAlerts::send('whatsapp-auth', 60, 'WhatsApp credentials rejected', [...])` with the status and error code only. Never the phone number or text (constitution, PlatformAlertNotification rule)
- [X] T050 [US4] Add `NotifyOverdueTasksJob` to `tests/Inventory/entry_points.php` with its covering test, then run `php artisan test tests/Feature/Tasks tests/Feature/ImportExport tests/Feature/Reservations tests/Feature/Knowledge tests/Feature/Concierge`

---

## Phase 7: User Story 5 - Each user chooses which optional notices email them (Priority: P2)

**Goal**: `GET` and `PUT /notification-preferences` ([contract](contracts/notifications-api.md)).

**Independent Test**: Switch email off for `task.overdue`: an overdue task then makes an inbox row and no mail. A mandatory kind with `email:false` is 422 (quickstart 7, 8, 15, 16).

### Tests for User Story 5

- [X] T051 [P] [US5] Create `tests/Feature/Core/NotificationPreferenceControllerTest.php`:
  - GET lists only kinds `receivableBy` the user (an employee without `conversations.view` does not see `guest.escalated`), each with `channels`, `email`, `email_default` and `mandatory`;
  - PUT `{preferences:[{kind:'task.overdue',email:false}]}` → 200, and the body reflects it;
  - after that, a `TaskOverdueNotification::via()` for that user is `['database']`;
  - PUT for a mandatory kind with false, an unknown kind, a database-only kind, or a kind not receivable → 422;
  - 0 or 51 items → 422;
  - an expired (read-only) account → 200;
  - an impersonation token → 403;
  - one user cannot affect another's rows.

### Implementation for User Story 5

- [X] T052 [P] [US5] Create `app/Http/Requests/Core/UpdateNotificationPreferencesRequest.php`: `preferences` `required|array|min:1|max:50`; `preferences.*.kind` `required`, `Rule::enum(NotificationKind::class)`; `preferences.*.email` `required|boolean`. An `after()` hook adds 422 errors for kinds that are mandatory with false ("<kind> is mandatory; its email cannot be switched off."), have no mail channel, or are not `receivableBy($this->user())`
- [X] T053 [P] [US5] Create `app/Http/Resources/Core/NotificationPreferenceResource.php` producing `{kind, channels, email, email_default, mandatory}` from a `NotificationKind` and the user. `email` is null with no mail channel
- [X] T054 [US5] Create `app/Http/Controllers/Core/NotificationPreferenceController.php`. `index` returns the receivable kinds in enum order through the resource. `update` `updateOrCreate`s one row per item on `user_id` + `kind`, then returns the same list. Both are scoped to `$request->user()` only
- [X] T055 [US5] Register in `routes/api.php`, beside the notifications routes: `Route::get('/notification-preferences', …index)`, and `Route::put('/notification-preferences', …update)->withoutMiddleware('subscription_active')->middleware('not_impersonating')`. Add the `PUT` route to `tests/Feature/Invariants/SubscriptionRouteInventoryTest.php`'s opt-out list. List both routes in `tests/Inventory/entry_points.php` with `NotificationPreferenceControllerTest` as the covering test
- [X] T056 [US5] Run `php artisan test tests/Feature/Core --parallel --processes=4`

---

## Phase 8: User Story 6 - Good-to-know notices and summaries (Priority: P3)

**Goal**: N9–N15 in the inbox, with N12 and N13 as daily summaries.

**Independent Test**: The morning summary for two arrivals without rooms sends one notice to `reservations.assign_room` holders, and none on a day with nothing to report (quickstart 13).

### Tests for User Story 6

- [X] T057 [P] [US6] Extend `tests/Feature/ImportExport/ReservationImportNoticeTest.php`: a completed import sends `import.completed` to the uploader, inbox only, with per-outcome counts, once
- [X] T058 [P] [US6] Extend `tests/Feature/Knowledge/KnowledgeDocumentNoticeTest.php`: an `ENCRYPTED` failure sends `knowledge.failed`, inbox only
- [X] T059 [P] [US6] Create `tests/Feature/AiPlatform/InsightsReadyNoticeTest.php`: a generated insight set sends `insights.ready` to `ai_insights.view` holders, inbox only, once per `AiInsights` row
- [X] T060 [P] [US6] Create `tests/Feature/Reservations/DailySummaryNoticeTest.php`:
  - at 08:10 hotel local time, two of today's arrivals each have a `reserved` reservation room with no room → one `summary.arrivals_without_room` per `reservations.assign_room` holder, naming both;
  - a second run that day → nothing;
  - 07:50 local → nothing;
  - no arrivals without a room → nothing;
  - skipped proactive messages from the previous local day → one `summary.proactive_skipped` to `recommendations.view` holders, with counts by reason; none when zero.
- [X] T061 [P] [US6] Create `tests/Feature/Tasks/TaskCompletedNoticeTest.php`: completion by someone other than `created_by_user_id` notifies the creator, inbox only; self-completion, or an AI/system-created task (null creator), notifies nobody
- [X] T062 [P] [US6] Create `tests/Feature/Core/AccountSecurityNoticesTest.php` (N15 part): changing an employee's `staff_role_id` notifies that employee, not the acting admin; updating a role's `permissions` notifies each user of the role; updating only its name notifies nobody

### Implementation for User Story 6

- [X] T063 [US6] In `app/Support/Import/Reservations/ReservationImportCompleter.php`, after setting `COMPLETED`, send `ReservationImportNotification(IMPORT_COMPLETED)` to `person(uploader)`, claimed with `import:{id}`. Counts come from the import's row outcomes (`ImportRowOutcome`)
- [X] T064 [US6] In `app/Jobs/IndexKnowledgeDocumentJob.php`, also send `KNOWLEDGE_FAILED` for non-billing failures (the T048 path)
- [X] T065 [P] [US6] Create `app/Notifications/InsightsReadyNotification.php` (`INSIGHTS_READY`, link `ai-insights/id`) and send it from `app/Jobs/CreateAiInsightsJob.php` after `AiInsights::create(...)` to `forKind(INSIGHTS_READY, hotelId)`, claimed with `insights:{id}`. Add lang keys
- [X] T066 [P] [US6] Create `app/Notifications/DailySummaryNotification.php` for `SUMMARY_ARRIVALS_WITHOUT_ROOM` / `SUMMARY_PROACTIVE_SKIPPED`. Constructor takes kind, hotel id, date and an `items` array: reservation ids and references for arrivals, counts by `ProactiveSkipReason` for skips. `link()` is null. Add lang keys
- [X] T067 [US6] Create `app/Jobs/SendDailyNotificationSummariesJob.php` (`DEFAULT` lane, `$timeout = 300`). For each hotel whose `CarbonImmutable::now($hotel->timezone)->hour === 8`, follow the `StartHousekeepingDayJob` selection, inside `runForHotel`:
  - Arrivals: reservations with arrival today (local) and a `ReservationRoomStatus::RESERVED` reservation room with null `room_id`.
  - Skipped: `ProactiveMessage` rows with `status = skipped` updated during the previous local day, grouped by skip reason.

  Send each non-empty summary to `forKind(kind, hotelId)`, claimed with `arrivals:{hotelId}:{date}` / `proactive-skips:{hotelId}:{date}`. Schedule `->hourly()->withoutOverlapping()` in `routes/console.php`. Check the actual arrival-date and room columns on `Reservation` / `ReservationRoom` before writing the query
- [X] T068 [P] [US6] Create `app/Notifications/TaskCompletedNotification.php` (`TASK_COMPLETED`, link tasks/id). In `app/Services/Tasks/TaskCommands.php`, where the status becomes `COMPLETED`, after commit, send it to `person(creator, hotelId, actor)` when `created_by_user_id` is set and differs from the actor, claimed with `task:{id}`
- [X] T069 [P] [US6] Create `app/Notifications/AccessChangedNotification.php` (`ACCOUNT_ACCESS_CHANGED`, `hotelId()` = the user's home hotel, link null, body names the new role or "default access"). Send it:
  - from `app/Http/Controllers/Core/UserController.php::update` when `staff_role_id` changed (it already keeps `$previousStaffRoleId`) to `person($user, …, actor)`, claimed with `role:{userId}:{newRoleId}:{$user->updated_at->timestamp}`;
  - from `app/Http/Controllers/Core/StaffRoleController.php::update` when `permissions` changed (`wasChanged('permissions')`) to each of `$staffRole->users`, minus the actor.

  Add lang keys
- [X] T070 [US6] Add `SendDailyNotificationSummariesJob` to `tests/Inventory/entry_points.php`, then run `php artisan test tests/Feature/ImportExport tests/Feature/Knowledge tests/Feature/AiPlatform tests/Feature/Reservations tests/Feature/Tasks tests/Feature/Core`

---

## Phase 9: User Story 7 - Account security and transparency notices (Priority: P3)

**Goal**: N7 admin changes, N16 monthly statement, N17 support session.

**Independent Test**: Promote an employee to admin, then impersonate them. The owner gets N7, and the user gets N7 and N17 (quickstart 12).

### Tests for User Story 7

- [X] T071 [P] [US7] Extend `tests/Feature/Core/AccountSecurityNoticesTest.php`:
  - the owner promoting an employee to admin → `account.admin_changed` to the owner and the user (both, even though the owner acted);
  - demoting, or deleting an admin → the same;
  - a super admin changing `group_role` through `/api/superadmin/users` → the same;
  - `Impersonation::start()` → `SupportSessionNotification` to the target, `mail` only, no inbox row, once per token;
  - the notices cannot be switched off (a preference row with false is ignored).
- [X] T072 [P] [US7] Create `tests/Feature/Billing/MonthlyStatementNoticeTest.php`: `Subscriptions::renew()` rolling a period sends `billing.statement` to the owner only, `mail` only, with the closed period's credits used, top-ups and payments, once per period (`statement:{periodId}`); the user can switch it off

### Implementation for User Story 7

- [X] T073 [P] [US7] Create `app/Notifications/AdminChangedNotification.php` (`ACCOUNT_ADMIN_CHANGED`, `hotelId()` null; `extra()` `['user_id','change' => 'promoted'|'demoted'|'removed'|'owner_changed']`; body names the user, never a password or token). Add lang keys
- [X] T074 [US7] Send it after commit from `app/Http/Controllers/Core/UserController.php` (`store` with role admin, `update` when `role` moves to or from admin, `destroy` of an admin) and from `app/Services/Superadmin/UserAdministration.php` (the same plus `group_role` changes). Recipients: `AccountRecipients::owner($accountId)` ∪ the user concerned (unless deleted), both kept even when they are the actor (N7 exception to FR-006). Claimed with `admin-change:{userId}:{change}:{$user->updated_at->timestamp}` (for `removed`, the id and the deletion time)
- [X] T075 [P] [US7] Create `app/Notifications/SupportSessionNotification.php` (`ACCOUNT_SUPPORT_SESSION`, mail only, `hotelId()` null). Body: when the session started, that it lasts up to 30 minutes, and that it is audited. It never names the super admin's email. Send it from `app/Services/Superadmin/Impersonation.php::start()` via `DB::afterCommit()` to `$target`, claimed with `impersonation:{tokenId}`. Add lang keys
- [X] T076 [P] [US7] Create `app/Notifications/MonthlyStatementNotification.php` (`BILLING_STATEMENT`, mail only). Data comes from `CreditStatement::usage($accountId, $period->starts_at, $period->ends_at)`, plus the period's top-up `Order`s and `Payment`s (totals in minor units, formatted for mail). Send it from `app/Services/Billing/Subscriptions.php::renew()` after the period rolls, after commit, to `AccountRecipients::owner()`, claimed with `statement:{closedPeriodId}`. Add lang keys
- [X] T077 [US7] Run `php artisan test tests/Feature/Core tests/Feature/Billing tests/Feature/Superadmin`

---

## Phase 10: Polish & Cross-Cutting Concerns

- [X] T078 [P] Create `app/Jobs/PruneNotificationsJob.php` (`DEFAULT` lane, `$timeout = 300`). It deletes `notifications` and `notification_receipts` with `created_at < now()->subDays(90)`, 1000 rows per chunk, using plain table deletes with no tenant scope. Schedule `->dailyAt('04:45')` in `routes/console.php`, and list it in `tests/Inventory/entry_points.php` as tenant-neutral, like `PruneReservationImportPreviewsJob`
- [X] T079 [P] Create `tests/Feature/Core/PruneNotificationsTest.php`: rows 91 days old are deleted and 89-day rows are kept, for both tables (quickstart 11)
- [X] T080 [P] Add a cross-tenant case to `tests/Feature/Invariants/TenantIsolationTest.php`'s pattern, or a dedicated test in `tests/Feature/Core/NotificationRecipientsTest.php`: a hotel B user never receives a hotel A notice of any permission-based kind, and `GET /notifications?hotel_id={hotel A}` as a hotel B user returns an empty list
- [X] T081 [P] Update `docs/notifications-api-documentation.md`:
  - the full catalogue (kind, trigger, recipients' permission, channels, mandatory);
  - the new `kind` and `hotel_id` filters and the `kind`, `hotel_id` and `link` fields;
  - visibility; 90-day retention;
  - `GET`/`PUT /notification-preferences` with every error from the contract.
- [X] T082 [P] Update `docs/staff-roles-api-documentation.md`'s permission reference: for each permission that now also picks notice recipients (`tasks.update`, `bookings.update_status`, `reservations.view`, `teams.update`, `conversations.view`, `guest_memories.delete`, `reservations.voucher_email`, `knowledge_documents.update`, `ai_insights.view`, `reservations.assign_room`, `recommendations.view`), add "also receives: <kinds>"
- [X] T083 [P] Write `docs/latest-changes-2026-12-06.md`:
  - inbox items gain `kind`, `hotel_id` and `link`;
  - `data` no longer repeats `title` and `body`;
  - notices move from admins to permission holders;
  - escalations send `guest.escalated` / `guest.memory_request` instead of the AI-task email;
  - the new preferences endpoints;
  - 90-day retention.
- [ ] T084 Hand the API changes to the frontend (constitution, Definition of Done #8). After T083, run the `/frontend-apply-changes` skill on `docs/latest-changes-2026-12-06.md`; it covers the inbox fields and filters, the preferences screen, and the new kinds
- [X] T085 Update `CLAUDE.md`'s Architecture section with a short "Notifications (spec 037)" paragraph: recipients only via `NotificationRecipients`, classes via `RoutedByKind`, dedupe via `NotificationReceipts`, and a new kind needs a `NotificationKind` case and a docs row
- [X] T086 **Run the `/simplify` skill** on every file changed in this branch (`git diff main --stat`), apply its fixes, then rerun the module runs from [quickstart.md](quickstart.md)
- [X] T087 Run `./vendor/bin/pint`, then `composer test` (full parallel run with the invariant tests). Fix failures inside the changed modules; report any outside them instead of editing unrelated code

---

## Dependencies & Execution Order

- **Phase 1 → Phase 2** blocks everything. Within Phase 2: T003 first; T004–T008 parallel; T009 after T008; T010–T011 after T009; T012 after T010; T013–T014 after T003; tests T015–T016 parallel once their code exists.
- **US1 (Phase 3)** needs only Phase 2.
- **US2 (Phase 4)** needs Phase 2. T028 edits `CreationNotificationService`, which T019 also edits, so do US1 first or merge carefully.
- **US3 (Phase 5)** needs Phase 2 and is independent of US1 and US2.
- **US4 (Phase 6)** needs Phase 2. T042 uses `taskRecipients()` from `CreationNotificationService` (after T019). T043 and T047 classes are reused by US6.
- **US5 (Phase 7)** needs Phase 2 only. Its `via()` assertion uses `TaskOverdueNotification` (T041); stub with any `RoutedByKind` class if US4 is not done yet.
- **US6 (Phase 8)** needs T043 and T047 (US4) for N9 and N10. Everything else needs only Phase 2.
- **US7 (Phase 9)** needs Phase 2 only. T074 and T069 both touch `UserController::update`, so sequence them.
- **Polish (Phase 10)** comes after the stories you ship. T086 (`/simplify`) and T087 are always last.

## Parallel Examples

```text
Phase 2:  T004, T005, T006, T007, T008 together
US1:      T017 + T018 (tests); then T020, T021, T022, T023 (four notification classes)
US2:      T025, T026, T027 together
US4:      T036–T040 (tests) together; T041, T043, T045, T047 (classes) together
US6:      T057–T062 (tests) together; T065, T066, T068, T069 together
US7:      T071, T072, T073, T075, T076 together
Polish:   T078–T083 together
```

## Implementation Strategy

1. **MVP**: Phases 1–2, then US1 (permission-based recipients) and US2 (guest escalation). Stop and run `php artisan test tests/Feature/Core tests/Feature/Activities tests/Feature/Reservations tests/Feature/Concierge`.
2. **Increment 2**: US3 (inbox for existing notices), then US4 (failures).
3. **Increment 3**: US5 (preferences). It matters as soon as US3 and US4 add email volume.
4. **Increment 4**: US6, US7.
5. **Finish**: Polish, `/simplify` (T086), Pint and `composer test` (T087).
