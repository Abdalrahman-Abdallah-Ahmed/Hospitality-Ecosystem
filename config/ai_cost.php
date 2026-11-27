<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pricing Bases
    |--------------------------------------------------------------------------
    |
    | Models whose provider rates change on a known date, priced under a
    | billing basis from jkudish/laravel-ai-pricing's snapshot that carries
    | dated rate windows. AiCostRecorder quotes the basis at the time of the
    | call, so a call made after the change is costed at the new rate. A
    | configured price in config/ai-pricing.php has no end date and would keep
    | the old one.
    |
    | Keys are `<laravel/ai provider>:<model>` as a response reports them. The
    | -standard bases assume the Gemini Developer API's standard service tier,
    | which is what the gemini driver uses. gemini-3.7-flash is a retired ID
    | Google routes to gemini-3.8-flash, so it bills as 3.8.
    |
    |   gemini-3.6/3.7/3.8-flash: rates double from 2027-01-01.
    |   gemini-4-argon: rates double from 2026-12-01.
    |
    */

    'pricing_bases' => [
        'gemini:gemini-3.8-flash' => 'gemini-3.8-flash-standard',
        'gemini:gemini-3.7-flash' => 'gemini-3.8-flash-standard',
        'gemini:gemini-3.6-flash' => 'gemini-3.6-flash-standard',
        'gemini:gemini-4-argon' => 'gemini-4-argon-standard',
    ],

    /*
    |--------------------------------------------------------------------------
    | Margin Alert
    |--------------------------------------------------------------------------
    |
    | Flag any account whose AI cost passes this share of its recorded
    | contract value. Both are in USD: providers bill in USD, cost is stored
    | in USD, and the contract value is recorded in USD. 0.50 = alert once
    | serving the account costs half of what it pays.
    |
    | This ALERTS ONLY and never throttles. A margin problem is a commercial
    | conversation or a misconfiguration; it is not a decision a cron job
    | should make about a paying customer's service.
    |
    */

    'alert_margin_threshold' => (float) env('AI_COST_ALERT_THRESHOLD', 0.50),

    /*
    |--------------------------------------------------------------------------
    | Hard Daily Ceiling (abuse stop)
    |--------------------------------------------------------------------------
    |
    | The one number here that MAY act automatically, in USD per account per
    | day. Its purpose is stopping runaway loops and hostile traffic, not
    | managing margin — so it is set well above any plausible day of normal
    | use, and crossing it means something is wrong rather than busy.
    |
    | It pairs with the per-guest limits in P1-002 A-3: that bounds a single
    | conversation, this bounds an entire account. Set to null to disable.
    |
    */

    'daily_ceiling_usd' => env('AI_COST_DAILY_CEILING_USD', 50.00),

    /*
    |--------------------------------------------------------------------------
    | Guest-Driven Share of the Ceiling
    |--------------------------------------------------------------------------
    |
    | Guest-message spend is stopped once it reaches this share of the daily
    | ceiling, so one abusive sender cannot use up the account's whole day
    | and lock the hotel's staff advisor and scheduled insights out with it.
    | 0.60 keeps at least 40% of the ceiling for the hotel's own work. Set to
    | null to let guest traffic use the full ceiling.
    |
    */

    'guest_share_of_daily_ceiling' => env('AI_COST_GUEST_CEILING_SHARE', 0.60),

];
