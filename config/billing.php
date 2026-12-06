<?php

/*
|--------------------------------------------------------------------------
| Platform billing (spec 034)
|--------------------------------------------------------------------------
|
| Trial and VAT settings for account subscriptions. Prices, room-count bands
| and credit rates are data in the catalogue, never config.
|
*/

return [
    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    // AI credits a trial carries. Granted by the credit ledger (SPEC-111).
    'trial_credit_allowance' => (int) env('BILLING_TRIAL_CREDIT_ALLOWANCE', 200),

    // Hotels a trial account may hold until it pays (FR-015a). A super admin
    // can raise it for one account.
    'trial_hotel_limit' => (int) env('BILLING_TRIAL_HOTEL_LIMIT', 1),

    // Days before the trial ends on which the owner is reminded, once each.
    'trial_reminder_days' => [3, 1],

    // Egypt's standard rate. A string: it is applied with exact decimal
    // arithmetic, never as a float.
    'vat_rate' => (string) env('BILLING_VAT_RATE', '0.1400'),

    // How long credits added by an upgrade stay usable (clarified 2026-11-28).
    'upgrade_credit_validity_months' => 12,

    // AI credit ledger (spec 035). Each new hotel gets a one-time allowance
    // for knowledge processing (D27), usable for 12 months.
    'onboarding_credit_allowance' => (int) env('BILLING_ONBOARDING_CREDIT_ALLOWANCE', 500),
    'onboarding_validity_months' => 12,

    // Default validity of credits a super admin adds by hand.
    'manual_credit_validity_months' => 12,

    // A guest of an account with no credits is told at most once per this window.
    'credits_guest_reply_seconds' => 86400,

    // Payments and billing standing (spec 036). An unpaid platform order is
    // overdue this many days after it is created. With no grace (0, the
    // default) the account is then billing-suspended (read-only) at once;
    // with grace it keeps full service for grace_days first. A suspended
    // account expires after the suspension length.
    'payment_window_days' => (int) env('BILLING_PAYMENT_WINDOW_DAYS', 7),
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 0),
    'grace_reminder_days' => [7, 1],
    'billing_suspension_days' => (int) env('BILLING_SUSPENSION_DAYS', 60),
    'suspension_expiry_reminder_days' => [7],

    // The payment provider (D26). `none` until a provider is chosen: online
    // payment answers "not available" and payments are recorded by hand.
    // `fake` is for tests and local walkthroughs, and is refused in production.
    'gateway' => [
        'driver' => env('BILLING_GATEWAY_DRIVER', 'none'),
        'return_url' => env('BILLING_GATEWAY_RETURN_URL'),
        'fake' => [
            'secret' => env('BILLING_GATEWAY_FAKE_SECRET', 'fake-secret'),
        ],
        // Kashier payment sessions (spec 038). The webhook signature is keyed
        // with the payment API key, which differs between test and live mode.
        'kashier' => [
            'merchant_id' => env('KASHIER_MERCHANT_ID'),
            'secret_key' => env('KASHIER_SECRET_KEY'),
            'api_key' => env('KASHIER_API_KEY'),
            'mode' => env('KASHIER_MODE', 'test'),
            'session_minutes' => (int) env('KASHIER_SESSION_MINUTES', 30),
            'allowed_methods' => env('KASHIER_ALLOWED_METHODS', 'card,wallet'),
        ],
        // A pending attempt is checked with the provider every 5 minutes
        // (routes/console.php) until this many hours after its page expired;
        // then it is abandoned (spec 038, FR-009, FR-010).
        // Declined tries one payment page takes before it closes (spec 038).
        'failed_tries_per_page' => (int) env('BILLING_GATEWAY_FAILED_TRIES_PER_PAGE', 3),
        'status_check_hours' => (int) env('BILLING_GATEWAY_STATUS_CHECK_HOURS', 24),
    ],
];
