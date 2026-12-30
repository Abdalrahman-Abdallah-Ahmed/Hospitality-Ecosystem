<?php

use App\Http\Controllers\Activities\ActivityAvailabilityController;
use App\Http\Controllers\Activities\ActivityCategoryController;
use App\Http\Controllers\Activities\ActivityController;
use App\Http\Controllers\Activities\BookingCancellationRequestController;
use App\Http\Controllers\Activities\BookingController;
use App\Http\Controllers\AiPlatform\AdvisorConversationController;
use App\Http\Controllers\AiPlatform\AiAdvisorController;
use App\Http\Controllers\AiPlatform\AiInsightsController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterUserController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Billing\CreditController;
use App\Http\Controllers\Billing\CreditEntryController;
use App\Http\Controllers\Billing\GatewayWebhookController;
use App\Http\Controllers\Billing\OrderController as BillingOrderController;
use App\Http\Controllers\Billing\OrderPaymentController;
use App\Http\Controllers\Billing\PaymentAttemptController;
use App\Http\Controllers\Billing\PaymentController;
use App\Http\Controllers\Billing\SubscriptionController;
use App\Http\Controllers\Billing\TopupController;
use App\Http\Controllers\Concierge\ConversationController;
use App\Http\Controllers\Concierge\GuestContactPreferenceController;
use App\Http\Controllers\Concierge\GuestController;
use App\Http\Controllers\Concierge\GuestMemoryController;
use App\Http\Controllers\Concierge\WhatsAppController;
use App\Http\Controllers\Core\AccountSettingsController;
use App\Http\Controllers\Core\CurrencyController;
use App\Http\Controllers\Core\DashboardController;
use App\Http\Controllers\Core\EventLogController;
use App\Http\Controllers\Core\HealthController;
use App\Http\Controllers\Core\HistoryController;
use App\Http\Controllers\Core\HotelController;
use App\Http\Controllers\Core\HotelPolicyController;
use App\Http\Controllers\Core\HotelSettingsController;
use App\Http\Controllers\Core\HotelSetupController;
use App\Http\Controllers\Core\NotificationController;
use App\Http\Controllers\Core\NotificationPreferenceController;
use App\Http\Controllers\Core\PermissionController;
use App\Http\Controllers\Core\PersonalSettingsController;
use App\Http\Controllers\Core\SettingsLogoController;
use App\Http\Controllers\Core\StaffRoleController;
use App\Http\Controllers\Core\UserController;
use App\Http\Controllers\Finance\SaleController;
use App\Http\Controllers\Housekeeping\HousekeepingBoardController;
use App\Http\Controllers\Housekeeping\MaintenanceTaskController;
use App\Http\Controllers\Housekeeping\RoomHousekeepingController;
use App\Http\Controllers\Housekeeping\TaskInspectionController;
use App\Http\Controllers\Housekeeping\TaskIssueController;
use App\Http\Controllers\ImportExport\ImportUploadController;
use App\Http\Controllers\ImportExport\ReservationImportController;
use App\Http\Controllers\ImportExport\ReservationImportPreviewController;
use App\Http\Controllers\Knowledge\KnowledgeBaseArticleController;
use App\Http\Controllers\Knowledge\KnowledgeDocumentController;
use App\Http\Controllers\Recommendations\AnalyticsController;
use App\Http\Controllers\Recommendations\ProactiveMessageController;
use App\Http\Controllers\Recommendations\RecommendationController;
use App\Http\Controllers\Reservations\ReservationBookingImpactController;
use App\Http\Controllers\Reservations\ReservationController;
use App\Http\Controllers\Reservations\ReservationVoucherController;
use App\Http\Controllers\Reservations\StayController;
use App\Http\Controllers\Reservations\VoucherTemplateController;
use App\Http\Controllers\Rooms\AvailabilityController;
use App\Http\Controllers\Rooms\RoomController;
use App\Http\Controllers\Rooms\RoomOutOfOrderController;
use App\Http\Controllers\Rooms\RoomTypeController;
use App\Http\Controllers\Tasks\TaskCategoryController;
use App\Http\Controllers\Tasks\TaskController;
use App\Http\Controllers\Tasks\TeamController;
use App\Http\Resources\UserResource;
use App\Support\Impersonation\CurrentImpersonation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/whatsapp', [WhatsAppController::class, 'whatsappVerify']);
Route::post('/whatsapp', [WhatsAppController::class, 'whatsappWebhook'])
    ->middleware('whatsapp.signature');

// Payment provider webhooks (spec 036). Outside the API key and login on
// purpose: a provider cannot send our key, so its signature, checked before
// anything is read, is the only proof. 404 while no provider is configured.
Route::post('/billing/webhooks/{provider}', GatewayWebhookController::class)->middleware('throttle:120,1');

// Full health check for the deploy and the uptime monitor: its own secret
// token, outside the API key and login (spec 017 FR-026).
Route::get('/health', HealthController::class)->middleware('throttle:30,1');

Route::middleware('api.key')->group(function () {
    Route::post('/register', [RegisterUserController::class, 'apiStore'])->middleware('throttle:register');
    // The codes a picker offers; registration needs them before anyone is signed in (spec 052).
    Route::get('/currencies', CurrencyController::class);
    Route::post('/login', [AuthenticatedSessionController::class, 'apiLogin'])->middleware('throttle:login')->name('login');
    // The second step of a two-factor login (spec 039).
    Route::post('/login/two-factor', [AuthenticatedSessionController::class, 'apiLoginTwoFactor'])->middleware('throttle:login');
    Route::post('/forgot-password', [PasswordResetController::class, 'request'])->middleware('throttle:forgot-password');
    Route::post('/reset-password', [PasswordResetController::class, 'store'])->middleware('throttle:login');
    Route::post('/pair', [WhatsAppController::class, 'pair'])->middleware('throttle:pair');

    // not_suspended, hotel_choice and no_super_admin are on the whole group, so a
    // new route can't be left out. A super admin's own token is refused here: they
    // use /api/superadmin, or impersonate a hotel user (spec 028).
    // subscription_active (spec 034) refuses writes for a read-only account; a
    // route that must keep working then opts out and is listed in
    // SubscriptionRouteInventoryTest.
    Route::middleware(['auth:sanctum', 'two_factor_enrolled', 'throttle:api', 'tenant', 'not_suspended', 'hotel_choice', 'no_super_admin', 'subscription_active'])->group(function () {
        // A suspended user, or one with a stale X-Hotel-Id, can still end their
        // session, and so can a super admin.
        Route::post('/logout', [AuthenticatedSessionController::class, 'apiLogout'])->withoutMiddleware(['two_factor_enrolled', 'not_suspended', 'hotel_choice', 'no_super_admin', 'subscription_active']);
        // loadMissing keeps the current hotel EnsureNotSuspended may have set. A
        // super admin reads it too, so the client can route them to their area.
        Route::get('/user', function (Request $request) {
            $body = UserResource::make($request->user()->loadMissing(['hotel.setup', 'team', 'staffRole']))->resolve();

            // Here only, not in UserResource, which also renders user lists.
            if ($impersonation = CurrentImpersonation::details()) {
                $body['impersonation'] = $impersonation;
            }

            return apiResponse('Authenticated user fetched successfully.', 200, $body);
        })->withoutMiddleware(['no_super_admin', 'two_factor_enrolled']);

        // The caller's own security (spec 039). Never in a support session, and
        // always open to a read-only account. Enrolling is all an enrol-only
        // token can do.
        Route::middleware('not_impersonating')->withoutMiddleware('subscription_active')->group(function () {
            Route::put('/user/password', [PasswordController::class, 'update']);
            Route::get('/user/sessions', [SessionController::class, 'index']);
            Route::delete('/user/sessions', [SessionController::class, 'destroyOthers']);
            Route::delete('/user/sessions/{session}', [SessionController::class, 'destroy']);
            Route::post('/user/two-factor', [TwoFactorController::class, 'store'])->withoutMiddleware('two_factor_enrolled');
            Route::post('/user/two-factor/confirm', [TwoFactorController::class, 'confirm'])->withoutMiddleware('two_factor_enrolled');
            Route::post('/user/two-factor/recovery-codes', [TwoFactorController::class, 'regenerate']);
            Route::delete('/user/two-factor', [TwoFactorController::class, 'destroy']);
        });
        // A device belongs to the user's home hotel, whichever hotel they're working in.
        Route::post('/connect', [WhatsAppController::class, 'connect'])->withoutMiddleware('hotel_choice')->middleware('not_impersonating');
        Route::get('/check-paired', [WhatsAppController::class, 'checkPaired'])->withoutMiddleware('hotel_choice');
        Route::get('/whatsapp-device', [WhatsAppController::class, 'device'])->withoutMiddleware('hotel_choice');
        Route::delete('/whatsapp-device', [WhatsAppController::class, 'unpair'])->withoutMiddleware('hotel_choice')->middleware('not_impersonating');
        Route::get('/dashboard', [DashboardController::class, 'generalData']);

        // The account subscription (spec 034). Only the owner changes it, and
        // may choose a plan while the account is read-only.
        Route::get('/subscription', [SubscriptionController::class, 'show']);
        Route::get('/plans', [SubscriptionController::class, 'plans']);
        Route::post('/subscription/plan', [SubscriptionController::class, 'choose'])->middleware('not_impersonating')->withoutMiddleware('subscription_active');
        Route::delete('/subscription/scheduled-change', [SubscriptionController::class, 'cancelScheduledChange'])->middleware('not_impersonating');
        Route::post('/subscription/cancel', [SubscriptionController::class, 'cancel'])->middleware('not_impersonating');
        Route::post('/subscription/resume', [SubscriptionController::class, 'resume'])->middleware('not_impersonating');
        Route::get('/subscription/orders', [BillingOrderController::class, 'index']);
        Route::get('/subscription/orders/{order}', [BillingOrderController::class, 'show']);

        // Payments (spec 036). The owner pays on the provider's page, also while the
        // account is read-only, so an unpaid account can always pay its way back.
        Route::post('/subscription/orders/{order}/pay', [OrderPaymentController::class, 'store'])->middleware('not_impersonating')->withoutMiddleware('subscription_active');
        Route::get('/subscription/payments', [PaymentController::class, 'index']);
        Route::get('/subscription/payment-attempts/{attempt}', [PaymentAttemptController::class, 'show']);

        // AI credits (spec 035). Admins see the balance; only the owner buys top-ups.
        Route::get('/credits', [CreditController::class, 'show']);
        Route::get('/credits/entries', [CreditEntryController::class, 'index']);
        Route::get('/credits/usage', [CreditController::class, 'usage']);
        Route::get('/topup-packs', [TopupController::class, 'packs']);
        Route::post('/subscription/topups', [TopupController::class, 'store'])->middleware('not_impersonating');

        // The signed-in user's own in-app notifications (spec 035). Marking read
        // works for a read-only account and is refused to a support session,
        // which must not clear them.
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->withoutMiddleware('subscription_active')->middleware('not_impersonating');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->withoutMiddleware('subscription_active')->middleware('not_impersonating');
        // Which notices also email the caller (spec 037). Their own settings
        // only; a read-only account may still change them, a support session not.
        Route::get('/notification-preferences', [NotificationPreferenceController::class, 'index']);
        Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update'])->withoutMiddleware('subscription_active')->middleware('not_impersonating');

        // Settings (spec 039): the hotel the request works in, by section and
        // permission; the account level, read by its admins and written by the
        // owner. SettingsPolicy decides; the controllers 404 a section or level
        // that does not exist, after the middleware (so a super admin gets 403).
        // The caller's own settings; a read-only account may still change
        // them, a support session not.
        Route::get('/settings/me', [PersonalSettingsController::class, 'show']);
        Route::patch('/settings/me', [PersonalSettingsController::class, 'update'])->withoutMiddleware('subscription_active')->middleware('not_impersonating');
        Route::get('/settings/hotel', [HotelSettingsController::class, 'index']);
        Route::get('/settings/hotel/{section}', [HotelSettingsController::class, 'show']);
        Route::patch('/settings/hotel/{section}', [HotelSettingsController::class, 'update']);
        Route::get('/settings/account', [AccountSettingsController::class, 'index']);
        Route::get('/settings/account/{section}', [AccountSettingsController::class, 'show']);
        // The two-factor rule: refused to a support session before anything else (FR-041).
        Route::patch('/settings/account/security', [AccountSettingsController::class, 'update'])
            ->defaults('section', 'security')->middleware('not_impersonating');
        Route::patch('/settings/account/{section}', [AccountSettingsController::class, 'update']);
        Route::post('/settings/{level}/{section}/logo', [SettingsLogoController::class, 'store']);
        Route::delete('/settings/{level}/{section}/logo', [SettingsLogoController::class, 'destroy']);

        // List exports (spec 021). Each sits above its resource routes so
        // `export` is never bound as a record id.
        Route::get('/activity/export', [ActivityController::class, 'export'])->middleware('throttle:exports');
        Route::get('/activity/{activity}/availability', ActivityAvailabilityController::class);
        Route::resource('/activity', ActivityController::class)->except(['edit', 'create']);
        Route::resource('/activity-category', ActivityCategoryController::class)->except(['edit', 'create']);
        Route::get('/availability', [AvailabilityController::class, 'index']);
        Route::get('/reservation/export', [ReservationController::class, 'export'])->middleware('throttle:exports');
        Route::get('/available-channels', [ReservationController::class, 'availableChannels']);
        Route::get('/reservation/unassigned-arrivals', [RoomController::class, 'unassignedArrivals']);
        // Rooms, activities and sales from any spreadsheet (spec 055).
        Route::post('/imports', [ImportUploadController::class, 'store']);
        Route::get('/imports', [ImportUploadController::class, 'index']);
        Route::get('/imports/{importUpload}', [ImportUploadController::class, 'show']);
        Route::post('/imports/{importUpload}/check', [ImportUploadController::class, 'check']);
        Route::post('/imports/{importUpload}/import', [ImportUploadController::class, 'import']);
        Route::delete('/imports/{importUpload}', [ImportUploadController::class, 'destroy']);

        Route::post('/reservation/import', [ReservationController::class, 'import']);
        // Before the /reservation resource, so "imports" is never bound as a reservation id.
        Route::get('/reservation/imports', [ReservationImportController::class, 'index']);
        Route::get('/reservation/imports/{reservationImport}', [ReservationImportController::class, 'show']);
        Route::get('/reservation/imports/{reservationImport}/rows', [ReservationImportController::class, 'rows']);
        Route::get('/reservation/imports/{reservationImport}/report', [ReservationImportController::class, 'report']);
        // Column mapping (016), also before the /reservation resource.
        Route::post('/reservation/import-previews', [ReservationImportPreviewController::class, 'store']);
        Route::get('/reservation/import-previews', [ReservationImportPreviewController::class, 'index']);
        Route::get('/reservation/import-previews/{reservationImportPreview}', [ReservationImportPreviewController::class, 'show']);
        Route::post('/reservation/import-previews/{reservationImportPreview}/confirm', [ReservationImportPreviewController::class, 'confirm']);
        Route::delete('/reservation/import-previews/{reservationImportPreview}', [ReservationImportPreviewController::class, 'destroy']);
        // What ending the reservation would do to its activity bookings (spec 046).
        Route::get('/reservation/{reservation}/activity-bookings/impact', ReservationBookingImpactController::class);
        Route::post('/reservation/{reservation}/check-in', [ReservationController::class, 'checkIn']);
        Route::post('/reservation/{reservation}/check-out', [ReservationController::class, 'checkOut']);
        Route::post('/reservation/{reservation}/no-show', [ReservationController::class, 'noShow']);
        Route::post('/reservation/{reservation}/undo-no-show', [ReservationController::class, 'undoNoShow']);

        // Reservation voucher (SPEC-013): a PDF rendered on the fly, emailed
        // only on a staff request.
        Route::put('/reservation/{reservation}/rooms', [RoomController::class, 'assign']);
        // Renders saved data, so it keeps working while the account is read-only.
        Route::post('/reservation/{reservation}/voucher', [ReservationVoucherController::class, 'generate'])->withoutMiddleware('subscription_active');
        Route::post('/reservation/{reservation}/voucher/email', [ReservationVoucherController::class, 'email']);
        Route::get('/reservation/{reservation}/voucher/emails', [ReservationVoucherController::class, 'emails']);
        Route::resource('/reservation', ReservationController::class)->except(['edit', 'create']);
        Route::get('/stays/arrivals', [StayController::class, 'arrivals']);
        Route::get('/stays/departures', [StayController::class, 'departures']);
        Route::get('/stays/in-house', [StayController::class, 'inHouse']);
        Route::get('/stays', [StayController::class, 'index']);
        Route::get('/stays/{stay}', [StayController::class, 'show']);
        Route::post('/stays/{stay}/check-in', [StayController::class, 'checkIn']);
        Route::post('/stays/{stay}/check-out', [StayController::class, 'checkOut']);
        Route::post('/stays/{stay}/no-show', [StayController::class, 'noShow']);
        Route::post('/stays/{stay}/undo-no-show', [StayController::class, 'undoNoShow']);
        Route::post('/stays/{stay}/move-room', [StayController::class, 'moveRoom']);
        Route::post('/reservation/{reservation}/recommendations', [RecommendationController::class, 'generate']);
        Route::post('/recommendation/{recommendation}/outcome', [RecommendationController::class, 'recordOutcome']);
        Route::post('/recommendation/{recommendation}/approve', [RecommendationController::class, 'approve']);
        Route::post('/recommendation/{recommendation}/reject', [RecommendationController::class, 'reject']);
        Route::post('/recommendations/decide', [RecommendationController::class, 'decide']);
        Route::get('/proactive-messages', [ProactiveMessageController::class, 'index']);
        Route::get('/proactive-messages/{proactiveMessage}', [ProactiveMessageController::class, 'show']);
        Route::resource('/recommendation', RecommendationController::class)->except(['edit', 'create', 'store']);
        Route::get('/booking/export', [BookingController::class, 'export'])->middleware('throttle:exports');
        Route::get('/booking/cancellation-requests', [BookingCancellationRequestController::class, 'index']);
        Route::post('/booking/{booking}/cancellation-request/approve', [BookingCancellationRequestController::class, 'approve']);
        Route::post('/booking/{booking}/cancellation-request/decline', [BookingCancellationRequestController::class, 'decline']);
        Route::post('/booking/{booking}/status', [BookingController::class, 'updateStatus']);
        Route::post('/booking', [BookingController::class, 'store']);
        Route::get('/booking', [BookingController::class, 'index']);
        Route::get('/booking/{booking}', [BookingController::class, 'show']);
        Route::patch('/booking/{booking}', [BookingController::class, 'update']);
        Route::get('/analytics/conversion', [AnalyticsController::class, 'conversion']);
        Route::get('/sales/summary', [SaleController::class, 'summary']);
        Route::get('/sales/stay-options', [SaleController::class, 'stayOptions']);
        Route::get('/sales/import/template', [SaleController::class, 'importTemplate']);
        Route::get('/sales', [SaleController::class, 'index']);
        Route::post('/sales', [SaleController::class, 'store']);
        Route::get('/sales/{sale}', [SaleController::class, 'show']);
        Route::post('/sales/{sale}/void', [SaleController::class, 'void']);
        Route::post('/booking/{booking}/pay', [SaleController::class, 'pay']);
        Route::post('/reservation/{reservation}/payments', [SaleController::class, 'payReservation']);
        // Creating and deleting a hotel is a platform action: routes/superadmin.php.
        // The list keeps every hotel, because it is how a client chooses one.
        Route::resource('/hotel', HotelController::class)->except(['store', 'destroy', 'edit', 'create'])
            ->withoutMiddlewareFor('index', 'hotel_choice');
        // The setup wizard (spec 033): owner only, for the hotel the request works in.
        Route::get('/hotel-setup', [HotelSetupController::class, 'show']);
        Route::get('/hotel-setup/catalog', [HotelSetupController::class, 'catalog']);
        Route::post('/hotel-setup/recommendation', [HotelSetupController::class, 'recommend']);
        Route::post('/hotel-setup/room-preview', [HotelSetupController::class, 'roomPreview']);
        Route::post('/hotel-setup/dismiss', [HotelSetupController::class, 'dismiss']);
        Route::post('/hotel-setup', [HotelSetupController::class, 'apply']);
        Route::delete('/hotel-setup', [HotelSetupController::class, 'undo']);
        Route::put('/room/{room}/housekeeping-status', [RoomHousekeepingController::class, 'update']);
        Route::post('/room/{room}/out-of-order', [RoomOutOfOrderController::class, 'store']);
        Route::patch('/room/{room}/out-of-order', [RoomOutOfOrderController::class, 'update']);
        Route::post('/room/{room}/return-to-service', [RoomOutOfOrderController::class, 'returnToService']);
        Route::get('/housekeeping/board', HousekeepingBoardController::class);
        Route::get('/maintenance/tasks', [MaintenanceTaskController::class, 'index']);
        Route::resource('/room', RoomController::class)->except(['edit', 'create']);
        Route::resource('/room-types', RoomTypeController::class)->except(['edit', 'create']);

        // Voucher templates (SPEC-013). The literal `fields` route comes first.
        Route::get('/voucher-templates/fields', [VoucherTemplateController::class, 'fields']);
        Route::get('/voucher-templates', [VoucherTemplateController::class, 'index']);
        Route::post('/voucher-templates', [VoucherTemplateController::class, 'store']);
        Route::get('/voucher-templates/{voucherTemplate}', [VoucherTemplateController::class, 'show']);
        Route::put('/voucher-templates/{voucherTemplate}', [VoucherTemplateController::class, 'update']);
        Route::delete('/voucher-templates/{voucherTemplate}', [VoucherTemplateController::class, 'destroy']);
        Route::put('/voucher-templates/{voucherTemplate}/layout', [VoucherTemplateController::class, 'layout']);
        Route::post('/voucher-templates/{voucherTemplate}/image', [VoucherTemplateController::class, 'replaceImage']);
        Route::get('/voucher-templates/{voucherTemplate}/image', [VoucherTemplateController::class, 'image']);
        Route::post('/voucher-templates/{voucherTemplate}/preview', [VoucherTemplateController::class, 'preview']);
        Route::get('/guest/export', [GuestController::class, 'export'])->middleware('throttle:exports');
        Route::put('/guest/{guest}/contact-preference', [GuestContactPreferenceController::class, 'update']);

        // What the AI remembers about a guest (SPEC-084). Written only by
        // extraction: no create or update routes.
        Route::get('/guest/{guest}/memories', [GuestMemoryController::class, 'index']);
        Route::delete('/guest/{guest}/memories/{memory}', [GuestMemoryController::class, 'destroy']);

        // Guest conversations, read-only (SPEC-082).
        Route::get('/conversations', [ConversationController::class, 'index']);
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
        Route::resource('/guest', GuestController::class)->except(['edit', 'create']);
        Route::resource('/hotel-policy', HotelPolicyController::class)->except(['edit', 'create', 'show']);
        Route::resource('/team', TeamController::class)->except(['edit', 'create']);
        Route::post('/team/{team}/members', [TeamController::class, 'addMember'])->middleware('not_impersonating');
        Route::resource('/task-category', TaskCategoryController::class)->except(['edit', 'create']);
        Route::post('/task/{task}/inspection', [TaskInspectionController::class, 'store']);
        Route::post('/task/{task}/issues', [TaskIssueController::class, 'store']);
        Route::resource('/task', TaskController::class)->except(['edit', 'create']);
        // An impersonation session reads these and can't change them, so it can
        // never set a lasting password (spec 027).
        Route::resource('/users', UserController::class)->except(['edit', 'create'])
            ->middlewareFor(['store', 'update', 'destroy'], 'not_impersonating');
        Route::delete('/users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->middleware('not_impersonating');
        Route::get('/permissions', [PermissionController::class, 'index']);
        Route::resource('/staff-roles', StaffRoleController::class)->except(['edit', 'create'])
            ->middlewareFor(['store', 'update', 'destroy'], 'not_impersonating');
        Route::resource('/ai-insights', AiInsightsController::class)->except(['edit', 'create', 'show', 'update', 'destroy']);
        Route::resource('/knowledge-base-articles', KnowledgeBaseArticleController::class)->except(['edit', 'create']);
        // `deleted` before `{id}`, or it would be read as a document id.
        Route::get('/knowledge-documents/deleted', [KnowledgeDocumentController::class, 'deleted']);
        Route::get('/knowledge-documents', [KnowledgeDocumentController::class, 'index']);
        Route::post('/knowledge-documents', [KnowledgeDocumentController::class, 'store']);
        Route::get('/knowledge-documents/{id}', [KnowledgeDocumentController::class, 'show']);
        Route::put('/knowledge-documents/{id}', [KnowledgeDocumentController::class, 'update']);
        Route::delete('/knowledge-documents/{id}', [KnowledgeDocumentController::class, 'destroy']);
        Route::post('/knowledge-documents/{id}/file', [KnowledgeDocumentController::class, 'replace']);
        Route::get('/knowledge-documents/{id}/download', [KnowledgeDocumentController::class, 'download']);
        Route::get('/knowledge-documents/{id}/text', [KnowledgeDocumentController::class, 'showText']);
        Route::put('/knowledge-documents/{id}/text', [KnowledgeDocumentController::class, 'correctText']);
        Route::delete('/knowledge-documents/{id}/text', [KnowledgeDocumentController::class, 'discardText']);
        Route::post('/knowledge-documents/{id}/reindex', [KnowledgeDocumentController::class, 'reindex']);
        Route::post('/knowledge-documents/{id}/restore', [KnowledgeDocumentController::class, 'restore']);
        // Refused in a session: the conversation and any write waiting for confirmation
        // belong to the user (spec 027).
        Route::post('/ai-advisor/chat', [AiAdvisorController::class, 'chat'])->middleware('not_impersonating');
        // The admin's own advisor chat history (spec 043). Refused in a session for
        // the same reason as the chat.
        Route::get('/ai-advisor/conversations', [AdvisorConversationController::class, 'index'])->middleware('not_impersonating');
        Route::get('/ai-advisor/conversations/{conversation}', [AdvisorConversationController::class, 'show'])->middleware('not_impersonating');
        Route::patch('/ai-advisor/conversations/{conversation}', [AdvisorConversationController::class, 'update'])->middleware('not_impersonating');
        Route::delete('/ai-advisor/conversations/{conversation}', [AdvisorConversationController::class, 'destroy'])->middleware('not_impersonating');
        Route::get('/event-log', [EventLogController::class, 'index']);
        Route::get('/event-log/filters', [EventLogController::class, 'filters']);
        Route::get('/history/{type}/{id}', [HistoryController::class, 'show']);
    });
});
