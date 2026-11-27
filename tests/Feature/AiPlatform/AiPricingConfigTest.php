<?php

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Http;

/*
 * Checks every rate in config/ai-pricing.php against OpenRouter's live model
 * list, the source the rates were taken from. It needs internet access, so it
 * is left out of the normal run (phpunit.xml excludes the group). Run it with:
 *
 *     php artisan test --group=live-pricing
 *
 * A failure means a provider changed a price (update the config) or a model
 * was retired (remove it from the config).
 */

const OPENROUTER_MODEL_LISTS = [
    'https://openrouter.ai/api/v1/models',
    'https://openrouter.ai/api/v1/embeddings/models',
];

/** The configured unit, and the OpenRouter pricing field it mirrors. */
const OPENROUTER_PRICE_FIELDS = [
    'input_tokens' => 'prompt',
    'output_tokens' => 'completion',
    'cached_input_tokens' => 'input_cache_read',
    'cache_write_input_tokens' => 'input_cache_write',
];

/**
 * OpenRouter's pricing per model id, fetched once per run.
 *
 * @return array<string, array<string, string>>
 */
function openRouterPrices(): array
{
    static $prices = null;

    if ($prices !== null) {
        return $prices;
    }

    // TestCase blocks real HTTP calls; this test exists to make them.
    Http::allowStrayRequests();

    $prices = [];

    foreach (OPENROUTER_MODEL_LISTS as $url) {
        $models = Http::timeout(30)->retry(2, 1000)->acceptJson()->get($url)->throw()->json('data');

        foreach ($models as $model) {
            $prices[$model['id']] = $model['pricing'] ?? [];
        }
    }

    return $prices;
}

/**
 * The OpenRouter id for a configured `<provider>:<model>` key: the reverse of
 * the mapping described at the top of config/ai-pricing.php.
 */
function openRouterId(string $identity): string
{
    [$provider, $model] = explode(':', $identity, 2);

    $prefix = [
        'gemini' => 'google',
        'xai' => 'x-ai',
        'mistral' => 'mistralai',
    ][$provider] ?? $provider;

    if ($provider === 'anthropic') {
        // claude-opus-5-5 → claude-opus-5.5
        $model = preg_replace('/(\d)-(\d)/', '$1.$2', $model);
    }

    return "{$prefix}/{$model}";
}

/**
 * The configured model keys, read from the file itself: Pest builds datasets
 * before the application (and so config()) exists.
 *
 * @return list<string>
 */
function configuredAiModels(): array
{
    return array_keys((require dirname(__DIR__, 3).'/config/ai-pricing.php')['prices']);
}

/**
 * A configured rate as USD per single token, the unit OpenRouter quotes in.
 *
 * @param  array{amount: string, per?: string}  $rate
 */
function perToken(array $rate): BigDecimal
{
    return BigDecimal::of($rate['amount'])->dividedByExact($rate['per'] ?? '1');
}

it('has a price for every configured model on openrouter', function () {
    $missing = collect(array_keys(config('ai-pricing.prices')))
        ->map(fn (string $identity) => openRouterId($identity))
        ->reject(fn (string $id) => array_key_exists($id, openRouterPrices()))
        ->values()
        ->all();

    expect($missing)->toBe([]);
})->group('live-pricing');

it('matches openrouter for every configured rate', function (string $identity) {
    $live = openRouterPrices()[openRouterId($identity)] ?? null;

    expect($live)->not->toBeNull("{$identity} is not listed on OpenRouter");

    $mismatches = [];

    foreach (config('ai-pricing.prices')[$identity] as $unit => $rate) {
        $field = OPENROUTER_PRICE_FIELDS[$unit] ?? null;

        if ($field === null) {
            $mismatches[] = "{$unit} has no OpenRouter counterpart";

            continue;
        }

        if (! isset($live[$field]) || $live[$field] === '') {
            $mismatches[] = "{$unit} is configured but OpenRouter no longer lists {$field}";

            continue;
        }

        $configured = perToken($rate);

        if (! $configured->isEqualTo(BigDecimal::of($live[$field]))) {
            $mismatches[] = "{$unit}: configured {$rate['amount']}/M, OpenRouter "
                .BigDecimal::of($live[$field])->multipliedBy(1_000_000)->strippedOfTrailingZeros().'/M';
        }
    }

    expect($mismatches)->toBe([]);
})->with(configuredAiModels(...))->group('live-pricing');

it('configures every unit openrouter bills for', function (string $identity) {
    $live = openRouterPrices()[openRouterId($identity)] ?? [];
    $configured = config('ai-pricing.prices')[$identity];

    // A unit the provider bills but the config leaves out makes every call
    // that uses it a partial, estimated quote.
    $unconfigured = collect(OPENROUTER_PRICE_FIELDS)
        ->filter(fn (string $field, string $unit) => ! isset($configured[$unit])
            && isset($live[$field]) && $live[$field] !== ''
            && ! BigDecimal::of($live[$field])->isZero())
        ->keys()
        ->all();

    expect($unconfigured)->toBe([]);
})->with(configuredAiModels(...))->group('live-pricing');
