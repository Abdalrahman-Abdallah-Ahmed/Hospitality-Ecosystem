<?php

use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;

/*
| Spec 053, FR-026: every text a user can read exists in Arabic. Missing text
| falls back to English at run time, so only this test can notice it.
|
| It reads the source, so it needs no database.
*/

/** Folders and files whose plain sentences are not translated yet. Each stage removes its own. */
function tcPending(): array
{
    return [
        'app/Ai/',
        'app/Enums/SaleCategory.php',
        'app/Exceptions/',
        'app/Http/Controllers/Activities/',
        'app/Http/Controllers/AiPlatform/',
        'app/Http/Controllers/Billing/',
        'app/Http/Controllers/Concerns/',
        'app/Http/Controllers/Concierge/',
        'app/Http/Controllers/Core/',
        'app/Http/Controllers/Finance/',
        'app/Http/Controllers/Housekeeping/',
        'app/Http/Controllers/ImportExport/',
        'app/Http/Controllers/Knowledge/',
        'app/Http/Controllers/Recommendations/',
        'app/Http/Controllers/Reservations/',
        'app/Http/Controllers/Rooms/',
        'app/Http/Controllers/Superadmin/',
        'app/Http/Controllers/Tasks/',
        'app/Http/Requests/',
        'app/Jobs/',
        'app/Models/',
        'app/Notifications/AiTaskCreatedNotification.php',
        'app/Notifications/BookingCancellationRequestedNotification.php',
        'app/Notifications/HousekeepingRoutingNotification.php',
        'app/Notifications/TaskAssignedNotification.php',
        'app/Notifications/WhatsAppReservationCreatedNotification.php',
        'app/Services/',
        'app/Support/Import/',
        'app/Support/Reservations/',
        'app/Support/Sales/',
        'app/Support/Settings/',
        'app/Support/Setup/',
    ];
}

/** Keyed files whose Arabic is not complete yet. */
const TC_PENDING_FILES = [
    'billing.php',
];

/** Text for developers and operators, which stays English (path => why). */
function tcDeveloperOnly(): array
{
    return [
        'app/Evals/' => 'the evaluation harness, run from the command line',
        'app/Console/' => 'command line output',
        'app/Notifications/PlatformAlertNotification.php' => 'operational alerts to the platform owner',
    ];
}

/** Sign-in and password request classes, translated in stage 1 although their folder is pending. */
const TC_DONE_IN_PENDING = [
    'app/Http/Requests/ForgotPasswordRequest.php',
    'app/Http/Requests/ResetPasswordRequest.php',
    'app/Http/Requests/RegisterUserRequest.php',
];

/** @return array<string, string> relative path => source */
function tcSources(): array
{
    static $sources = null;

    if ($sources !== null) {
        return $sources;
    }

    $sources = [];

    foreach (['app', 'bootstrap'] as $folder) {
        foreach (Finder::create()->files()->in(base_path($folder))->exclude('cache')->name('*.php') as $file) {
            $sources[$folder.'/'.str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
        }
    }

    return $sources;
}

function tcUnder(string $path, array $prefixes): bool
{
    foreach ($prefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            return true;
        }
    }

    return false;
}

/** The `:names` a text takes, however often each plural form repeats them. */
function tcPlaceholders(string $text): array
{
    preg_match_all('/:[a-z_]+/i', $text, $matches);
    $names = array_unique(array_map('strtolower', $matches[0]));
    sort($names);

    return $names;
}

it('has Arabic for every sentence passed to the translator', function () {
    $arabic = json_decode(file_get_contents(lang_path('ar.json')), true, flags: JSON_THROW_ON_ERROR);
    $missing = [];

    foreach (tcSources() as $path => $source) {
        preg_match_all('/(?<![\w>])(?:__|trans_choice)\(\s*(\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\$])*")\s*[,)]/s', $source, $matches);

        foreach ($matches[1] as $literal) {
            $key = $literal[0] === "'"
                ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($literal, 1, -1))
                : stripcslashes(substr($literal, 1, -1));

            // `file.key` names a keyed file, which the next test compares.
            if (preg_match('/^[a-z0-9_]+(\.[\w-]+)+$/i', $key)) {
                continue;
            }

            if (! array_key_exists($key, $arabic)) {
                $missing[] = "{$path}: {$key}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('keeps the same placeholders in every Arabic sentence', function () {
    $arabic = json_decode(file_get_contents(lang_path('ar.json')), true, flags: JSON_THROW_ON_ERROR);
    $wrong = [];

    foreach ($arabic as $english => $translation) {
        // A plural form may word a count instead of showing it.
        if (array_diff(tcPlaceholders($english), [':count']) !== array_diff(tcPlaceholders($translation), [':count'])) {
            $wrong[] = $english;
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the same keys and placeholders in both languages of every file', function () {
    $files = fn (string $locale) => collect(glob(lang_path("{$locale}/*.php")))->map(fn ($file) => basename($file))->sort()->values()->all();

    expect($files('ar'))->toBe($files('en'));

    $wrong = [];

    foreach (array_diff($files('en'), TC_PENDING_FILES) as $file) {
        $english = Arr::dot(require lang_path("en/{$file}"));
        $arabic = Arr::dot(require lang_path("ar/{$file}"));

        foreach (array_diff_key($english, $arabic) + array_diff_key($arabic, $english) as $key => $value) {
            $wrong[] = "{$file}: {$key} is in one language only";
        }

        foreach (array_intersect_key($english, $arabic) as $key => $value) {
            // A field name is a name, not a sentence; plural forms may spell out a count.
            if (str_starts_with($key, 'attributes.') || ! is_string($value)) {
                continue;
            }

            if (array_diff(tcPlaceholders($value), [':count']) !== array_diff(tcPlaceholders((string) $arabic[$key]), [':count'])) {
                $wrong[] = "{$file}: {$key} takes different placeholders";
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('passes no plain sentence to anything a user reads', function () {
    $sentence = '([\'"])[A-Z][^\'"\n]*\s[^\'"\n]*';
    $patterns = [
        "/\\b(?:apiResponse|abort)\\(\\s*{$sentence}/",
        "/\\babort_(?:if|unless)\\([^;]*?,\\s*\\d{3}\\s*,\\s*{$sentence}/s",
        "/withMessages\\(\\s*\\[[^\\]]*?=>\\s*\\[?\\s*{$sentence}/s",
        "/\\\$fail\\(\\s*{$sentence}/",
        "/errors\\(\\)->add\\([^,]+,\\s*{$sentence}/",
        "/new\\s+(?:DomainRuleException|BillingRuleException|HttpException|AccessDeniedHttpException)\\(\\s*{$sentence}/",
        "/->(?:subject|line|greeting|action)\\(\\s*{$sentence}/",
        "/\\bconst\\s+[A-Z_]+\\s*=\\s*{$sentence}[.!?]['\"]/",
        "/(?:'message'|\"message\")\\s*=>\\s*{$sentence}[.!?]['\"]/",
    ];

    $found = [];

    foreach (tcSources() as $path => $source) {
        if (tcUnder($path, array_keys(tcDeveloperOnly())) || (tcUnder($path, tcPending()) && ! in_array($path, TC_DONE_IN_PENDING, true))) {
            continue;
        }

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [, $offset]) {
                    $found[] = $path.':'.(substr_count($source, "\n", 0, $offset) + 1);
                }
            }
        }
    }

    expect(array_values(array_unique($found)))->toBe([]);
});

it('lists only pending folders that exist', function () {
    expect(array_values(array_filter(tcPending(), fn (string $path) => ! file_exists(base_path($path)))))->toBe([]);
});
