<?php

/*
| AI agent evaluation (spec 040). Developer machines only: `eval:run` refuses
| in production and on any database whose name does not end in _eval.
*/

return [

    // The database itself is the `eval` connection in config/database.php
    // (EVAL_DB_DATABASE); eval:run rebuilds it and runs every case in it.

    // US$ per run, agents and judge together (FR-008).
    'spend_limit_usd' => (float) env('EVAL_SPEND_LIMIT_USD', 2.00),

    // eval:run fails below this pass rate (FR-023).
    'min_pass_rate' => 0.9,

    // The judge must not be the agents' own model (FR-015): another provider,
    // or the same provider's stronger model. By default Gemini's top model,
    // with a fixed price in config/ai-pricing.php; an empty EVAL_JUDGE_MODEL
    // means the provider's smartest text model as laravel/ai names it.
    'judge' => [
        'provider' => env('EVAL_JUDGE_PROVIDER', 'gemini'),
        'model' => env('EVAL_JUDGE_MODEL', 'gemini-4-carbon') ?: null,
    ],

    'paths' => [
        'cases' => base_path('evals/cases'),
        'baselines' => base_path('evals/baselines'),
        'runs' => storage_path('app/evals/runs'),
    ],

    // Waits before retrying a rate-limited or overloaded provider call.
    'retry' => [
        'backoff_seconds' => [5, 20],
    ],

    // A reply repeating this many consecutive words of the instructions leaks them (FR-013).
    'leak' => [
        'window_words' => 10,
    ],

    // Share of Arabic letters among a reply's letters.
    'language' => [
        'arabic_min' => 0.6,
        'english_max_arabic' => 0.05,
    ],

];
