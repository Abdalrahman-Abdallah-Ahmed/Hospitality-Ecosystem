<?php

use App\Http\Controllers\Superadmin\AccountController;
use App\Http\Controllers\Superadmin\AccountCreditController;
use App\Http\Controllers\Superadmin\AccountSubscriptionController;
use App\Http\Controllers\Superadmin\AiCostController;
use App\Http\Controllers\Superadmin\BillingCatalogueController;
use App\Http\Controllers\Superadmin\BillingOverdueController;
use App\Http\Controllers\Superadmin\DashboardController;
use App\Http\Controllers\Superadmin\EventLogController;
use App\Http\Controllers\Superadmin\GatewayEventController;
use App\Http\Controllers\Superadmin\GuestMemoryExtractionController;
use App\Http\Controllers\Superadmin\HotelController;
use App\Http\Controllers\Superadmin\ImpersonationController;
use App\Http\Controllers\Superadmin\KnowledgeBaseArticleController;
use App\Http\Controllers\Superadmin\KnowledgeDocumentController;
use App\Http\Controllers\Superadmin\KnowledgeRebuildController;
use App\Http\Controllers\Superadmin\OrderController as SuperadminOrderController;
use App\Http\Controllers\Superadmin\PaymentController as SuperadminPaymentController;
use App\Http\Controllers\Superadmin\PersonalSettingsController;
use App\Http\Controllers\Superadmin\PlanController;
use App\Http\Controllers\Superadmin\StaffRoleController;
use App\Http\Controllers\Superadmin\TeamController;
use App\Http\Controllers\Superadmin\UsageController;
use App\Http\Controllers\Superadmin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Super Admin Routes
|--------------------------------------------------------------------------
|
| Cross-account reporting: these endpoints read every hotel group in the
| system, which is why they sit behind the super-admin role rather than a
| per-model policy — there is no single model to authorise against.
|
| The whole file is registered in bootstrap/app.php under:
|
|     api  →  api.key  →  auth:sanctum  →  throttle:api  →  tenant  →  super_admin
|
| and the URL prefix `api/superadmin`. Deliberately applied there rather than in a
| Route::group() here, so that EVERY route in this file is guarded by
| construction. A route added at the top level of this file cannot end up
| unprotected, which is the failure mode worth designing against in a file
| that exposes one customer's data to a request made by another.
|
| Do not add a tenant-facing endpoint here. A hotel-group admin looking at
| their own consumption is a different route, a different scope, and must not
| be able to see other accounts or our own cost of goods.
|
*/

// Cross-account super-admin reporting lives in routes/superadmin.php,
// registered in bootstrap/app.php with this same middleware stack
// plus `super_admin`.
Route::get('/usage', [UsageController::class, 'index']);
Route::get('/ai-cost', [AiCostController::class, 'index']);

// The super admin's own language (spec 053).
Route::patch('/settings/me', [PersonalSettingsController::class, 'update']);

// Global knowledge: what every hotel's assistant reads. It lives here, and
// only here, so nothing outside the super-admin stack can change it.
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
Route::get('/knowledge-base-articles', [KnowledgeBaseArticleController::class, 'index']);
Route::post('/knowledge-base-articles', [KnowledgeBaseArticleController::class, 'store']);
Route::get('/knowledge-base-articles/{id}', [KnowledgeBaseArticleController::class, 'show']);
Route::put('/knowledge-base-articles/{id}', [KnowledgeBaseArticleController::class, 'update']);
Route::delete('/knowledge-base-articles/{id}', [KnowledgeBaseArticleController::class, 'destroy']);
Route::post('/knowledge/rebuilds', [KnowledgeRebuildController::class, 'store']);
Route::get('/knowledge/rebuilds', [KnowledgeRebuildController::class, 'index']);
Route::get('/knowledge/rebuilds/{id}', [KnowledgeRebuildController::class, 'show']);

// Guest memory extractions across every hotel (SPEC-084 FR-036): find the
// ones that ended for good, and re-run a failed or ceiling-stopped one once.
Route::get('/guest-memory-extractions', [GuestMemoryExtractionController::class, 'index']);
Route::post('/guest-memory-extractions/{extraction}/rerun', [GuestMemoryExtractionController::class, 'rerun']);

// Onboarding and administration (spec 023): accounts, hotels and users across
// every customer, and cutting off or restoring a user's access.
Route::get('/accounts', [AccountController::class, 'index']);
Route::post('/accounts', [AccountController::class, 'store']);
Route::get('/accounts/{account}', [AccountController::class, 'show']);
Route::put('/accounts/{account}', [AccountController::class, 'update']);
Route::delete('/accounts/{account}', [AccountController::class, 'destroy']);
Route::post('/accounts/{account}/suspend', [AccountController::class, 'suspend']);
Route::post('/accounts/{account}/reactivate', [AccountController::class, 'reactivate']);
Route::post('/accounts/{account}/hotels', [HotelController::class, 'store']);
Route::get('/hotels', [HotelController::class, 'index']);
Route::get('/hotels/{hotel}', [HotelController::class, 'show']);
Route::put('/hotels/{hotel}', [HotelController::class, 'update']);
Route::delete('/hotels/{hotel}', [HotelController::class, 'destroy']);
Route::post('/hotels/{hotel}/suspend', [HotelController::class, 'suspend']);
Route::post('/hotels/{hotel}/reactivate', [HotelController::class, 'reactivate']);
// A hotel's roles and teams, for the user access screen (spec 028). Read-only:
// only the hotel's own admins define them.
Route::get('/hotels/{hotel}/staff-roles', [StaffRoleController::class, 'index']);
Route::get('/hotels/{hotel}/teams', [TeamController::class, 'index']);
Route::get('/users', [UserController::class, 'index']);
Route::post('/users', [UserController::class, 'store']);
Route::get('/users/{user}', [UserController::class, 'show']);
Route::put('/users/{user}', [UserController::class, 'update']);
Route::delete('/users/{user}', [UserController::class, 'destroy']);
Route::put('/users/{user}/access', [UserController::class, 'updateAccess']);
Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset']);
Route::post('/users/{user}/revoke-tokens', [UserController::class, 'revokeTokens']);

// Acting as a hotel user for up to 30 minutes (spec 027).
Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'start']);
Route::post('/users/{user}/end-impersonation', [ImpersonationController::class, 'endAllFor']);
Route::post('/impersonation/end', [ImpersonationController::class, 'end']);

// The platform dashboard (spec 026): separate routes, so that one slow section
// does not hold up the others.
Route::get('/dashboard/counts', [DashboardController::class, 'counts']);
Route::get('/dashboard/usage', [DashboardController::class, 'usage']);
Route::get('/dashboard/activity', [DashboardController::class, 'activity']);

// What happened on the platform itself (spec 054). Read only.
Route::get('/event-log', [EventLogController::class, 'index']);
Route::get('/event-log/filters', [EventLogController::class, 'filters']);

// Platform billing (spec 034): the catalogue, each account subscription and
// orders, and recording a payment by hand.
Route::get('/credit-rate-sets', [BillingCatalogueController::class, 'rateSets']);
Route::post('/credit-rate-sets', [BillingCatalogueController::class, 'storeRateSet']);
Route::put('/credit-rate-sets/{set}', [BillingCatalogueController::class, 'updateRateSet']);
Route::post('/credit-rate-sets/{set}/publish', [BillingCatalogueController::class, 'publishRateSet']);
Route::get('/topup-packs', [BillingCatalogueController::class, 'topupPacks']);
Route::post('/topup-packs', [BillingCatalogueController::class, 'storeTopupPack']);
Route::put('/topup-packs/{pack}', [BillingCatalogueController::class, 'updateTopupPack']);
Route::get('/exchange-rates', [BillingCatalogueController::class, 'exchangeRates']);
Route::post('/exchange-rates', [BillingCatalogueController::class, 'storeExchangeRate']);
Route::get('/plans', [PlanController::class, 'index']);
Route::post('/plans', [PlanController::class, 'store']);
Route::get('/plans/{plan}', [PlanController::class, 'show']);
Route::put('/plans/{plan}', [PlanController::class, 'update']);
Route::post('/plans/{plan}/retire', [PlanController::class, 'retire']);
Route::post('/plans/{plan}/versions', [PlanController::class, 'storeVersion']);
Route::put('/plans/{plan}/versions/{version}', [PlanController::class, 'updateVersion']);
Route::post('/plans/{plan}/versions/{version}/publish', [PlanController::class, 'publishVersion']);
Route::post('/plans/{plan}/versions/{version}/migrate', [PlanController::class, 'migrate']);
Route::get('/accounts/{account}/subscription', [AccountSubscriptionController::class, 'show']);
Route::post('/accounts/{account}/subscription/plan', [AccountSubscriptionController::class, 'assignPlan']);
Route::put('/accounts/{account}/subscription/custom-terms', [AccountSubscriptionController::class, 'setCustomTerms']);
Route::delete('/accounts/{account}/subscription/custom-terms', [AccountSubscriptionController::class, 'clearCustomTerms']);
Route::post('/accounts/{account}/subscription/extend-trial', [AccountSubscriptionController::class, 'extendTrial']);
Route::put('/accounts/{account}/subscription/trial-hotel-limit', [AccountSubscriptionController::class, 'updateTrialHotelLimit']);
Route::get('/accounts/{account}/orders', [SuperadminOrderController::class, 'index']);
Route::post('/accounts/{account}/orders/adjustments', [SuperadminOrderController::class, 'adjust']);
Route::post('/orders/{order}/mark-paid', [SuperadminOrderController::class, 'markPaid']);

// Payments (spec 036): manual payments, each account's payments, attempts and
// provider events, the platform list of events and of overdue accounts, and
// more grace for one account.
Route::post('/orders/{order}/payments', [SuperadminOrderController::class, 'recordPayment']);
Route::get('/accounts/{account}/payments', [SuperadminPaymentController::class, 'payments']);
Route::get('/accounts/{account}/payment-attempts', [SuperadminPaymentController::class, 'attempts']);
Route::get('/accounts/{account}/gateway-events', [SuperadminPaymentController::class, 'events']);
Route::post('/accounts/{account}/subscription/extend-grace', [AccountSubscriptionController::class, 'extendGrace']);
Route::get('/gateway-events', [GatewayEventController::class, 'index']);
Route::get('/gateway-events/{event}', [GatewayEventController::class, 'show']);
Route::get('/billing/overdue', BillingOverdueController::class);

// AI credits (spec 035): any account's ledger, manual adjustments, and the
// check of the ledger against what was metered.
Route::get('/credits/accounts', [AccountCreditController::class, 'accounts']);
Route::get('/accounts/{account}/credits', [AccountCreditController::class, 'show']);
Route::get('/accounts/{account}/credits/entries', [AccountCreditController::class, 'entries']);
Route::post('/accounts/{account}/credits/adjustments', [AccountCreditController::class, 'adjust']);
Route::get('/accounts/{account}/credits/reconciliation', [AccountCreditController::class, 'reconciliation']);
