<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI Pricing (jkudish/laravel-ai-pricing)
|--------------------------------------------------------------------------
|
| The only source of AI cost in this system: AiCostRecorder prices every
| provider call through this package, and these configured prices win over
| every catalog it would otherwise consult.
|
| Rates are USD per million tokens, taken from OpenRouter's public model
| list (https://openrouter.ai/api/v1/models and /api/v1/embeddings/models),
| retrieved 2026-11-26. Keys are `<laravel/ai provider>:<model>`, so they
| match the provider and model names a response reports. OpenRouter's ids map
| as google → gemini, x-ai → xai, mistralai → mistral, and Anthropic's dotted
| versions (claude-opus-5.5) become the API's dashed ids (claude-opus-5-5).
|
| Units: input_tokens (fresh input), output_tokens (includes reasoning),
| cached_input_tokens (cache reads), cache_write_input_tokens (cache writes).
| A model that reports a unit with no rate here is priced as partial and the
| row is flagged estimated, so every unit a provider bills needs a rate.
|
| To check these against the live list:
|     php artisan test --group=live-pricing
|
| Changing a rate here does not touch rows already logged: cost is computed
| and stored when the call is made.
|
| Models whose rates change on a known date (Gemini 3.6/3.7/3.8 Flash and
| 4 Argon, whose introductory rates end) are NOT listed here: a configured
| price has no end date, so it would keep pricing calls at the old rate. They
| are priced under the package snapshot's dated billing bases instead, mapped
| in config/ai_cost.php `pricing_bases`.
|
*/

return [
    'currency' => 'USD',

    // Never reach OpenRouter or Portkey while pricing a call: the call is on
    // a guest's request path. A model missing below falls back to the
    // package's bundled snapshot, and failing that is logged as unpriced.
    // Cast here: env() leaves "0" and "1" as strings, and the package refuses
    // anything but a boolean, which would stop every call being priced.
    'offline' => filter_var(env('AI_PRICING_OFFLINE', true), FILTER_VALIDATE_BOOLEAN),

    'cache_store' => null,
    'cache_ttl' => 86_400,

    'prices' => [

        // --- Google ------------------------------------------------------
        'gemini:gemini-4-neon' => [
            'input_tokens' => ['amount' => '3.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '15.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.15', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-4-carbon' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.1875', 'per' => '1000000'],
        ],
        'gemini:gemini-4-hydrogen' => [
            'input_tokens' => ['amount' => '1.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '7.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.075', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-3.5-flash' => [
            'input_tokens' => ['amount' => '1.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '9.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.15', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-3.5-flash-lite' => [
            'input_tokens' => ['amount' => '0.30', 'per' => '1000000'],
            'output_tokens' => ['amount' => '2.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.03', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-3.1-pro-preview' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '12.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.375', 'per' => '1000000'],
        ],
        'gemini:gemini-3.1-flash-lite' => [
            'input_tokens' => ['amount' => '0.25', 'per' => '1000000'],
            'output_tokens' => ['amount' => '1.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.025', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-3-flash-preview' => [
            'input_tokens' => ['amount' => '0.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '3.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.05', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-2.5-pro' => [
            'input_tokens' => ['amount' => '1.25', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.125', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.375', 'per' => '1000000'],
        ],
        'gemini:gemini-2.5-flash' => [
            'input_tokens' => ['amount' => '0.30', 'per' => '1000000'],
            'output_tokens' => ['amount' => '2.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.03', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-2.5-flash-lite' => [
            'input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.40', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.01', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.0833333333333333', 'per' => '1000000'],
        ],
        'gemini:gemini-embedding-2' => [
            'input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
        ],
        'gemini:gemini-embedding-001' => [
            'input_tokens' => ['amount' => '0.15', 'per' => '1000000'],
        ],

        // --- OpenAI ------------------------------------------------------
        'openai:gpt-6.2-astra' => [
            'input_tokens' => ['amount' => '8.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '40.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.40', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '10.00', 'per' => '1000000'],
        ],
        'openai:gpt-6.2-sol' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '2.50', 'per' => '1000000'],
        ],
        'openai:gpt-6.1-terra' => [
            'input_tokens' => ['amount' => '1.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '5.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.05', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '1.25', 'per' => '1000000'],
        ],
        'openai:gpt-6-luna' => [
            'input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.01', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.125', 'per' => '1000000'],
        ],
        'openai:gpt-5.5' => [
            'input_tokens' => ['amount' => '5.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '30.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.50', 'per' => '1000000'],
        ],
        'openai:gpt-5.4' => [
            'input_tokens' => ['amount' => '2.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '15.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.25', 'per' => '1000000'],
        ],
        'openai:gpt-5.4-pro' => [
            'input_tokens' => ['amount' => '30.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '180.00', 'per' => '1000000'],
        ],
        'openai:gpt-5.4-mini' => [
            'input_tokens' => ['amount' => '0.75', 'per' => '1000000'],
            'output_tokens' => ['amount' => '4.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.075', 'per' => '1000000'],
        ],
        'openai:gpt-5.4-nano' => [
            'input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
            'output_tokens' => ['amount' => '1.25', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.02', 'per' => '1000000'],
        ],
        'openai:gpt-5-mini' => [
            'input_tokens' => ['amount' => '0.25', 'per' => '1000000'],
            'output_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.025', 'per' => '1000000'],
        ],
        'openai:gpt-4.1-mini' => [
            'input_tokens' => ['amount' => '0.40', 'per' => '1000000'],
            'output_tokens' => ['amount' => '1.60', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
        ],
        'openai:gpt-4o' => [
            'input_tokens' => ['amount' => '2.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '1.25', 'per' => '1000000'],
        ],
        'openai:gpt-4o-mini' => [
            'input_tokens' => ['amount' => '0.15', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.60', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.075', 'per' => '1000000'],
        ],
        'openai:text-embedding-3-large' => [
            'input_tokens' => ['amount' => '0.13', 'per' => '1000000'],
        ],
        'openai:text-embedding-3-small' => [
            'input_tokens' => ['amount' => '0.02', 'per' => '1000000'],
        ],

        // --- Anthropic ---------------------------------------------------
        'anthropic:claude-fable-5-2' => [
            'input_tokens' => ['amount' => '8.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '40.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '10.00', 'per' => '1000000'],
        ],
        'anthropic:claude-opus-5-5' => [
            'input_tokens' => ['amount' => '4.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '20.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '5.00', 'per' => '1000000'],
        ],
        'anthropic:claude-sonnet-5-5' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '2.50', 'per' => '1000000'],
        ],
        'anthropic:claude-haiku-5-5' => [
            'input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.01', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '0.125', 'per' => '1000000'],
        ],
        'anthropic:claude-opus-5' => [
            'input_tokens' => ['amount' => '5.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '25.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.50', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '6.25', 'per' => '1000000'],
        ],
        'anthropic:claude-sonnet-5' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '10.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '2.50', 'per' => '1000000'],
        ],
        'anthropic:claude-sonnet-4-5' => [
            'input_tokens' => ['amount' => '3.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '15.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.30', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '3.75', 'per' => '1000000'],
        ],
        'anthropic:claude-haiku-4-5' => [
            'input_tokens' => ['amount' => '1.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '5.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
            'cache_write_input_tokens' => ['amount' => '1.25', 'per' => '1000000'],
        ],

        // --- xAI ---------------------------------------------------------
        'xai:grok-4.7' => [
            'input_tokens' => ['amount' => '2.00', 'per' => '1000000'],
            'output_tokens' => ['amount' => '6.00', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.50', 'per' => '1000000'],
        ],
        'xai:grok-4.3' => [
            'input_tokens' => ['amount' => '1.25', 'per' => '1000000'],
            'output_tokens' => ['amount' => '2.50', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
        ],

        // --- DeepSeek ----------------------------------------------------
        'deepseek:deepseek-v4.1-flash' => [
            'input_tokens' => ['amount' => '0.0507', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.2028', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.001014', 'per' => '1000000'],
        ],
        'deepseek:deepseek-v4-pro' => [
            'input_tokens' => ['amount' => '0.81134', 'per' => '1000000'],
            'output_tokens' => ['amount' => '1.5593', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.20', 'per' => '1000000'],
        ],

        // --- Mistral -----------------------------------------------------
        'mistral:mistral-large-4-0' => [
            'input_tokens' => ['amount' => '0.70', 'per' => '1000000'],
            'output_tokens' => ['amount' => '2.10', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.07', 'per' => '1000000'],
        ],
        'mistral:mistral-medium-3-5' => [
            'input_tokens' => ['amount' => '1.50', 'per' => '1000000'],
            'output_tokens' => ['amount' => '7.50', 'per' => '1000000'],
        ],
        'mistral:mistral-small-2603' => [
            'input_tokens' => ['amount' => '0.15', 'per' => '1000000'],
            'output_tokens' => ['amount' => '0.60', 'per' => '1000000'],
            'cached_input_tokens' => ['amount' => '0.015', 'per' => '1000000'],
        ],
        'mistral:mistral-embed-2312' => [
            'input_tokens' => ['amount' => '0.10', 'per' => '1000000'],
        ],
    ],

    'openrouter' => [
        'endpoint' => 'https://openrouter.ai/api/v1/models',
    ],

    'portkey' => [
        'endpoint' => 'https://configs.portkey.ai/pricing/{provider}.json',
        'providers' => [],
    ],
];
