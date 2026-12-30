<?php

/*
| Entry-point inventory (spec 017, research R1).
|
| The entry points themselves are DISCOVERED by the tests (routes, queued jobs,
| scheduled events, AI tools; see Tests\Support\EntryPointDiscovery). This file
| only holds what discovery cannot decide on its own: which test covers an
| entry point the generic checks cannot drive, which jobs deliberately cross
| hotels and why, intended global data, and list routes that return a fixed
| shape rather than a list. EntryPointInventoryTest fails when an entry point
| is neither covered nor listed here, or when an entry here no longer exists.
|
| A route entry has either 'covered_by' (the description of an existing test,
| exactly as written in it(...)) or 'reason' (why it reads and writes no
| tenant data at all).
*/

$stamped = 'stamps hotel_id automatically on create when the model omits it';
$documents = 'keeps one hotel out of another hotel knowledge documents (SPEC-008 FR-040)';
$voucherTemplates = 'keeps one hotel out of another hotel voucher templates (SPEC-013)';

return [
    'routes' => [
        // Creates with no foreign key to another tenant record: the new row
        // is stamped with the caller's hotel, whatever the body says.
        'POST api/activity' => ['covered_by' => $stamped],
        'POST api/activity-category' => ['covered_by' => $stamped],
        'POST api/guest' => ['covered_by' => $stamped],
        'POST api/hotel-policy' => ['covered_by' => $stamped],
        // The setup wizard (spec 033): always the hotel the request works in.
        'POST api/hotel-setup' => ['covered_by' => 'keeps one hotel setup out of another hotel'],
        'POST api/hotel-setup/room-preview' => ['covered_by' => 'keeps one hotel room preview from reading another hotel room numbers'],
        'POST api/hotel-setup/dismiss' => ['covered_by' => 'keeps one hotel reminder dismissal out of another hotel'],
        'DELETE api/hotel-setup' => ['covered_by' => 'keeps one hotel undo out of another hotel'],
        'POST api/hotel-setup/recommendation' => ['reason' => 'Maps the answers to a preset; reads and writes no tenant data beyond the owner check'],
        'POST api/knowledge-base-articles' => ['covered_by' => 'creates an article scoped to the caller own hotel, ignoring a spoofed hotel_id'],
        'POST api/room-types' => ['covered_by' => $stamped],
        'POST api/staff-roles' => ['covered_by' => $stamped],
        'POST api/team' => ['covered_by' => $stamped],
        'POST api/ai-insights' => ['covered_by' => 'generates insights for the caller\'s own hotel only (spec 017)'],

        // Records addressed by a plain {id} rather than a bound model.
        'GET api/knowledge-documents/{id}' => ['covered_by' => $documents],
        'PUT api/knowledge-documents/{id}' => ['covered_by' => $documents],
        'DELETE api/knowledge-documents/{id}' => ['covered_by' => $documents],
        'GET api/knowledge-documents/{id}/download' => ['covered_by' => $documents],
        'GET api/knowledge-documents/{id}/text' => ['covered_by' => $documents],
        'PUT api/knowledge-documents/{id}/text' => ['covered_by' => $documents],
        'DELETE api/knowledge-documents/{id}/text' => ['covered_by' => $documents],
        'POST api/knowledge-documents' => ['covered_by' => $documents],
        'POST api/knowledge-documents/{id}/file' => ['covered_by' => $documents],
        'POST api/knowledge-documents/{id}/reindex' => ['covered_by' => $documents],
        'POST api/knowledge-documents/{id}/restore' => ['covered_by' => $documents],
        'GET api/history/{type}/{id}' => ['covered_by' => 'hides another hotel\'s guest memory history, and unknown ids'],

        // Voucher templates: bound to a model the shared fixtures cannot build
        // (it needs an uploaded image), and a multipart create.
        'POST api/voucher-templates' => ['covered_by' => $voucherTemplates],
        'GET api/voucher-templates/{voucherTemplate}' => ['covered_by' => $voucherTemplates],
        'PUT api/voucher-templates/{voucherTemplate}' => ['covered_by' => $voucherTemplates],
        'DELETE api/voucher-templates/{voucherTemplate}' => ['covered_by' => $voucherTemplates],
        'PUT api/voucher-templates/{voucherTemplate}/layout' => ['covered_by' => $voucherTemplates],
        'POST api/voucher-templates/{voucherTemplate}/image' => ['covered_by' => $voucherTemplates],
        'GET api/voucher-templates/{voucherTemplate}/image' => ['covered_by' => $voucherTemplates],
        'POST api/voucher-templates/{voucherTemplate}/preview' => ['covered_by' => $voucherTemplates],

        // Bound to records the shared fixtures cannot build generically.
        'GET api/conversations/{conversation}' => ['covered_by' => 'keeps one hotel out of another hotel guest conversations (SPEC-082 FR-005)'],
        'GET api/guest/{guest}/memories' => ['covered_by' => 'keeps one hotel out of another hotel guest memories (SPEC-084)'],
        'DELETE api/guest/{guest}/memories/{memory}' => ['covered_by' => 'will not delete a memory through another guest'],
        'GET api/hotel/{hotel}' => ['covered_by' => 'rejects an admin viewing a hotel they do not own'],
        'PUT api/hotel/{hotel}' => ['covered_by' => 'rejects an admin updating a hotel they do not own'],
        'PATCH api/hotel/{hotel}' => ['covered_by' => 'rejects an admin updating a hotel they do not own'],
        'GET api/users/{user}' => ['covered_by' => 'rejects an admin viewing a user belonging to a different hotel'],
        'PUT api/users/{user}' => ['covered_by' => 'rejects an admin updating a user belonging to a different hotel'],
        'PATCH api/users/{user}' => ['covered_by' => 'rejects an admin updating a user belonging to a different hotel'],
        'DELETE api/users/{user}' => ['covered_by' => 'rejects an admin deleting a user belonging to a different hotel'],

        // Flows the generic rules cannot drive.
        'POST api/ai-advisor/chat' => ['covered_by' => 'never shows or changes another hotel\'s records, whatever identifiers the AI passes'],
        // The advisor chat history (spec 043): the id is a string the service scopes to the
        // admin and hotel, not a bound model, so the generic bound-record check cannot drive it.
        'GET api/ai-advisor/conversations/{conversation}' => ['covered_by' => 'keeps one hotel out of another hotel advisor conversations (spec 043)'],
        'PATCH api/ai-advisor/conversations/{conversation}' => ['covered_by' => 'keeps one hotel out of another hotel advisor conversations (spec 043)'],
        'DELETE api/ai-advisor/conversations/{conversation}' => ['covered_by' => 'keeps one hotel out of another hotel advisor conversations (spec 043)'],
        'POST api/recommendations/decide' => ['covered_by' => 'keeps one hotel out of another hotel recommendation approvals (SPEC-071 FR-039)'],
        'POST api/reservation/import' => ['covered_by' => 'keeps one hotel out of another hotel reservation imports and their data (SPEC-100/101)'],
        'POST api/reservation/import-previews' => ['covered_by' => 'keeps one hotel out of another hotel import previews (016)'],
        'POST api/imports' => ['covered_by' => 'keeps one hotel out of another hotel\'s import uploads (spec 055)'],
        'POST api/whatsapp' => ['covered_by' => 'does not find a matching guest from a different hotel'],
        'POST api/connect' => ['covered_by' => 'creates an expiring whatsapp pairing code for an authenticated user'],
        'DELETE api/whatsapp-device' => ['covered_by' => 'only ever unpairs the caller\'s own device'],

        // No tenant data read or written.
        'GET api/whatsapp' => ['reason' => 'Meta webhook verification handshake: compares a token, touches no records'],
        'POST api/logout' => ['reason' => 'Deletes only the caller\'s own access token'],

        // Billing (spec 034): account-level, read through the caller's own account.
        'GET api/subscription/orders/{order}' => ['covered_by' => 'keeps one account out of another account orders (FR-032)'],
        'POST api/subscription/plan' => ['covered_by' => 'records a pending choice and a first order, leaving the trial running (US2-1, US2-2)'],
        'POST api/subscription/cancel' => ['covered_by' => 'cancels to the period end and clears a scheduled change (US6-1)'],
        'POST api/subscription/resume' => ['covered_by' => 'resumes before the period ends (US6-2)'],
        'DELETE api/subscription/scheduled-change' => ['covered_by' => 'cancels a scheduled change (US4-3)'],
        // AI credits (spec 035): account-level, or the caller's own notifications.
        // Payments (spec 036): the caller's own account only.
        'POST api/subscription/orders/{order}/pay' => ['covered_by' => 'refuses paid and voided orders and hides other accounts orders'],
        // Kashier payment sessions (spec 038): the caller's own account only.
        'GET api/subscription/payment-attempts/{attempt}' => ['covered_by' => 'refuses employees and keeps one account out of another account attempts'],
        'POST api/subscription/topups' => ['covered_by' => 'orders a top-up for the owner and grants it once paid (US6-1, US6-2)'],
        'POST api/notifications/read-all' => ['covered_by' => 'marks only the caller\'s own notifications read'],
        'POST api/notifications/{notification}/read' => ['covered_by' => 'never finds another user\'s notification'],
        // Staff notices (spec 037): the caller's own email settings.
        'PUT api/notification-preferences' => ['covered_by' => 'changes only the caller\'s own settings'],

        // Settings (spec 039): the hotel the request works in, or its account;
        // a section is a name, not a record.
        // The caller's own security (spec 039): their own tokens and two-factor only.
        'PUT api/user/password' => ['covered_by' => 'changes the password only with the current one, and can sign out other sessions (Q24)'],
        'DELETE api/user/sessions' => ['covered_by' => 'lists the user\'s own sessions with their device, and ends one or all others (Q25)'],
        'DELETE api/user/sessions/{session}' => ['covered_by' => 'lists the user\'s own sessions with their device, and ends one or all others (Q25)'],
        'POST api/user/two-factor' => ['covered_by' => 'asks for a second step once two-factor is on, and uses a recovery code once (Q26)'],
        'POST api/user/two-factor/confirm' => ['covered_by' => 'asks for a second step once two-factor is on, and uses a recovery code once (Q26)'],
        'POST api/user/two-factor/recovery-codes' => ['covered_by' => 'asks for a second step once two-factor is on, and uses a recovery code once (Q26)'],
        'DELETE api/user/two-factor' => ['covered_by' => 'holds every admin, the owner too, to the owner\'s two-factor rule (Q27)'],
        'PATCH api/settings/account/security' => ['covered_by' => 'holds every admin, the owner too, to the owner\'s two-factor rule (Q27)'],
        'DELETE api/users/{user}/two-factor' => ['covered_by' => 'lets whoever may edit a user reset their two-factor (FR-039)'],
        // Own data only: the caller's language and quiet hours, no other user's id.
        'PATCH api/settings/me' => ['covered_by' => 'returns the language with the profile and lets the user change it'],
        'GET api/settings/hotel/{section}' => ['covered_by' => 'never lets one hotel read or change another account\'s settings (spec 039)'],
        'PATCH api/settings/hotel/{section}' => ['covered_by' => 'never lets one hotel read or change another account\'s settings (spec 039)'],
        'GET api/settings/account/{section}' => ['covered_by' => 'refuses employees, and the owner of another account'],
        'PATCH api/settings/account/{section}' => ['covered_by' => 'refuses employees, and the owner of another account'],
        'POST api/settings/{level}/{section}/logo' => ['covered_by' => 'stores a logo for the hotel the request works in only'],
        'DELETE api/settings/{level}/{section}/logo' => ['covered_by' => 'stores a logo for the hotel the request works in only'],
    ],
    // 'hotel': runs inside TenantContext::runForHotel (checked by JobTenantIsolationTest).
    // 'cross_hotel': deliberately crosses hotels; the reason says why.
    // 'none': reads and writes no tenant records.
    'jobs' => [
        'App\\Jobs\\Billing\\AdvanceSubscriptionsJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level subscription lifecycle: reminders, expiry and renewal (spec 034)'],
        'App\\Jobs\\Billing\\ExpireCreditGrantsJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level AI credit ledger: expires grants past their expiry (spec 035)'],
        'App\\Jobs\\Billing\\EnforceBillingStandingJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level billing standing: grace, billing suspension and its end (spec 036)'],
        'App\\Jobs\\Billing\\ProcessGatewayEventJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level payments: applies one provider event to an order (spec 036)'],
        'App\\Jobs\\Billing\\RefreshPendingPaymentAttemptsJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level payments: settles pending gateway attempts with the provider (spec 038)'],
        'App\\Jobs\\CreateAiInsightsJob' => ['scope' => 'hotel'],
        'App\\Jobs\\EvaluateProactiveTriggersJob' => ['scope' => 'hotel'],
        'App\\Jobs\\ExpireRecommendationsJob' => ['scope' => 'hotel'],
        'App\\Jobs\\ExtractGuestMemoriesJob' => ['scope' => 'hotel'],
        'App\\Jobs\\FollowUpBookingsJob' => ['scope' => 'hotel'],
        'App\\Jobs\\GenerateActivityRecommendationsJob' => ['scope' => 'hotel'],
        'App\\Jobs\\IndexKnowledgeDocumentJob' => ['scope' => 'hotel'],
        'App\\Jobs\\MatchRecommendationOutcomesJob' => ['scope' => 'hotel'],
        'App\\Jobs\\NotifyOverdueTasksJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SendDailyNotificationSummariesJob' => ['scope' => 'hotel'],
        'App\\Jobs\\PrepareReservationImportJob' => ['scope' => 'hotel'],
        'App\\Jobs\\ProcessInboundWhatsAppMessageJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SendBookingUpdateJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SendGuestRequestNoticeJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SendProactiveMessageJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SendReservationVoucherEmailJob' => ['scope' => 'hotel'],
        'App\\Jobs\\StartHousekeepingDayJob' => ['scope' => 'hotel'],
        'App\\Jobs\\SyncKnowledgeChunksJob' => ['scope' => 'hotel'],
        'App\\Jobs\\WriteReservationImportJob' => ['scope' => 'hotel'],
        'App\\Jobs\\PruneNotificationsJob' => ['scope' => 'cross_hotel', 'reason' => 'Platform-wide removal of in-app notifications and their receipts older than 90 days (spec 037)'],
        'App\\Jobs\\RunImportJob' => ['scope' => 'hotel'],
        'App\\Jobs\\PruneImportUploadsJob' => ['scope' => 'cross_hotel', 'reason' => 'Platform-wide removal of expired import uploads and their files (spec 055)'],
        'App\\Jobs\\PruneReservationImportPreviewsJob' => ['scope' => 'cross_hotel', 'reason' => 'Platform-wide removal of expired import previews and their files'],
        'App\\Jobs\\PurgeDeletedKnowledgeDocumentsJob' => ['scope' => 'cross_hotel', 'reason' => 'Platform-wide removal of knowledge documents deleted more than 30 days ago'],
        'App\\Jobs\\RetryGuestMemoryExtractionsJob' => ['scope' => 'cross_hotel', 'reason' => 'Finds every hotel\'s due retries; each ExtractGuestMemoriesJob it dispatches scopes itself to one hotel'],
        'App\\Jobs\\Metering\\RebuildUsageCountersJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level (HotelGroup) metering rebuilt from meter events'],
        'App\\Jobs\\AiCost\\FlagAiCostOverrunsJob' => ['scope' => 'cross_hotel', 'reason' => 'Account-level (HotelGroup) AI cost check'],
        'App\\Jobs\\SendWhatsAppMessageJob' => ['scope' => 'none', 'reason' => 'Sends prepared text to a phone number; reads no records'],
    ],
    // Every scheduled entry in routes/console.php; each is a job listed above
    // or a command that reads no tenant data.
    'scheduled' => [
        'App\\Jobs\\Billing\\AdvanceSubscriptionsJob',
        'App\\Jobs\\Billing\\ExpireCreditGrantsJob',
        'App\\Jobs\\Billing\\EnforceBillingStandingJob',
        'App\\Jobs\\Billing\\RefreshPendingPaymentAttemptsJob',
        'App\\Jobs\\AiCost\\FlagAiCostOverrunsJob',
        'App\\Jobs\\EvaluateProactiveTriggersJob',
        'App\\Jobs\\ExpireRecommendationsJob',
        'App\\Jobs\\FollowUpBookingsJob',
        'App\\Jobs\\MatchRecommendationOutcomesJob',
        'App\\Jobs\\NotifyOverdueTasksJob',
        'App\\Jobs\\Metering\\RebuildUsageCountersJob',
        'App\\Jobs\\PruneNotificationsJob',
        'App\\Jobs\\PruneImportUploadsJob',
        'App\\Jobs\\PruneReservationImportPreviewsJob',
        'App\\Jobs\\PurgeDeletedKnowledgeDocumentsJob',
        'App\\Jobs\\RetryGuestMemoryExtractionsJob',
        'App\\Jobs\\SendDailyNotificationSummariesJob',
        'App\\Jobs\\StartHousekeepingDayJob',
        'queue:check-waits',
        'sanctum:prune-expired --hours=1',
    ],
    // Intended global records (FR-007): visible to the AI for every hotel,
    // never readable or changeable through the hotel routes.
    'global_data' => [
        'App\\Models\\KnowledgeBaseArticle' => ['covered_by' => 'keeps global articles out of reach on the hotel routes'],
        'App\\Models\\KnowledgeDocument' => ['covered_by' => 'keeps global documents out of reach on the hotel routes, download included'],
    ],
    'route_exceptions' => [
        // GET routes that are not paginated lists, and why that is bounded (FR-018).
        'bounded_list' => [
            'GET api/dashboard' => 'Fixed-shape daily figures; its lists are one day of the hotel\'s arrivals, departures and VIPs',
            'GET api/analytics/conversion' => 'Fixed-shape report',
            'GET api/permissions' => 'The permission enum, a fixed list',
            'GET api/event-log/filters' => 'The choices of each activity log filter: enums, and the distinct actions, tools and staff of one hotel (spec 050)',
            'GET api/hotel-setup' => 'One hotel\'s setup state (spec 033)',
            'GET api/hotel-setup/catalog' => 'The five fixed setup presets and their questions (spec 033)',
            'GET api/available-channels' => 'The booking channel enum, a fixed list',
            'GET api/voucher-templates/fields' => 'The voucher field enum, a fixed list',
            'GET api/user' => 'The caller\'s own user record',
            'GET api/notification-preferences' => 'The notice kinds the caller can receive: a fixed list (spec 037)',
            'GET api/settings/hotel' => 'The fixed settings sections of one hotel (spec 039)',
            'GET api/user/sessions' => 'The caller\'s own sign-in tokens, which expire after seven days (spec 039)',
            'GET api/settings/me' => 'The caller\'s own settings: a fixed shape (spec 039)',
            'GET api/settings/account' => 'The fixed settings sections of one account (spec 039)',
            'GET api/subscription' => 'The caller\'s account subscription: one record (spec 034)',
            'GET api/credits' => 'The account\'s credit balance: one record and its spendable grants (spec 035)',
            'GET api/credits/usage' => 'Fixed-shape credit usage report: one row per AI action and per hotel (spec 035)',
            'GET api/topup-packs' => 'The published top-up packs: a short catalogue a super admin keeps (spec 035)',
            'GET api/whatsapp-device' => 'The caller\'s own device: one record at most',
            'GET api/housekeeping/board' => 'One row per room of the hotel: bounded by its room count',
            'GET api/stays/arrivals' => 'One day\'s front-desk list: bounded by the hotel\'s rooms; overdue arrivals are cleared by no-show',
            'GET api/stays/departures' => 'One day\'s front-desk list: bounded by the hotel\'s rooms',
            'GET api/stays/in-house' => 'Stays in house now: bounded by the hotel\'s rooms',
            // Sales (spec 049).
            'GET api/sales/summary' => 'Totals per currency and category: a fixed shape',
            'GET api/sales/stay-options' => 'Guests in the house at one moment, at most 20',
            'GET api/sales/import/template' => 'A file download with no hotel data',
            // List exports (spec 021): a file, not a page; bounded by exports.max_rows.
            'GET api/reservation/export' => 'A file download, refused above exports.max_rows (spec 021)',
            'GET api/activity/export' => 'A file download, refused above exports.max_rows (spec 021)',
            'GET api/booking/export' => 'A file download, refused above exports.max_rows (spec 021)',
            'GET api/guest/export' => 'A file download, refused above exports.max_rows (spec 021)',
        ],
    ],
];
