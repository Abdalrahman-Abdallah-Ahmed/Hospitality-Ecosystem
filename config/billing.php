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
];
