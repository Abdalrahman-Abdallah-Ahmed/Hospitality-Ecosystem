<?php

use App\Enums\BookingEndCause;
use App\Enums\BookingStatus;
use App\Enums\CleaningReason;
use App\Enums\EscalationRequestType;
use App\Enums\HousekeepingKind;
use App\Enums\HousekeepingStatusesEnum;
use App\Enums\ReservationStatus;
use App\Enums\StayStatus;
use App\Support\Localization\Words;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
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
        'app/Exceptions/AiSpendCeilingExceededException.php',
        'app/Exceptions/Billing/',
        'app/Exceptions/PendingConfirmationChangedException.php',
        'app/Http/Controllers/AiPlatform/',
        'app/Http/Controllers/Billing/',
        'app/Http/Controllers/Core/',
        'app/Http/Controllers/ImportExport/',
        'app/Http/Controllers/Knowledge/',
        'app/Http/Controllers/Recommendations/',
        'app/Http/Controllers/Superadmin/',
        'app/Http/Requests/ConfirmReservationImportPreviewRequest.php',
        'app/Http/Requests/EventLogIndexRequest.php',
        'app/Http/Requests/Knowledge/',
        'app/Http/Requests/RecommendationIndexRequest.php',
        'app/Http/Requests/Setup/',
        'app/Http/Requests/Superadmin/',
        'app/Http/Requests/UpdateNotificationPreferencesRequest.php',
        'app/Http/Requests/Vouchers/',
        'app/Jobs/',
        'app/Models/CreditEntry.php',
        'app/Models/CreditRateSet.php',
        'app/Notifications/AiTaskCreatedNotification.php',
        'app/Notifications/BookingCancellationRequestedNotification.php',
        'app/Notifications/HousekeepingRoutingNotification.php',
        'app/Notifications/TaskAssignedNotification.php',
        'app/Notifications/WhatsAppReservationCreatedNotification.php',
        'app/Services/Ai/',
        'app/Services/Billing/',
        'app/Services/Exports/',
        'app/Services/HotelSetupService.php',
        'app/Services/Knowledge/',
        'app/Services/Metering/',
        'app/Services/RecommendationDeliveryService.php',
        'app/Services/RecommendationOutcomeService.php',
        'app/Services/Recommendations/',
        'app/Services/Reports/',
        'app/Services/Settings/',
        'app/Services/Superadmin/',
        'app/Services/Vouchers/',
        'app/Support/Import/',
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

it('has every keyed text the code names', function () {
    $missing = [];

    foreach (tcSources() as $path => $source) {
        preg_match_all('/(?<![\w>])(?:__|trans_choice)\(\s*\'([a-z0-9_]+(?:\.[\w-]+)+)\'\s*[,)]/', $source, $matches);

        foreach ($matches[1] as $key) {
            if (! Lang::has($key, 'en', false)) {
                $missing[] = "{$path}: {$key}";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('names every status and system text in both languages', function (string $locale) {
    $keys = [
        ...array_map(fn (CleaningReason $case) => "system_tasks.cleaning.{$case->value}", CleaningReason::cases()),
        ...array_map(fn (BookingEndCause $case) => "system_tasks.booking_ended.{$case->value}", BookingEndCause::cases()),
        ...array_map(fn (EscalationRequestType $case) => "system_tasks.memory_request.{$case->value}", EscalationRequestType::cases()),
    ];

    expect(array_values(array_filter($keys, fn (string $key) => ! Lang::has($key, $locale, false))))->toBe([]);

    app()->setLocale($locale);

    foreach ([ReservationStatus::class, StayStatus::class, BookingStatus::class, HousekeepingStatusesEnum::class, HousekeepingKind::class] as $enum) {
        foreach ($enum::cases() as $case) {
            expect(Words::status($case))->not->toStartWith('words.');
        }
    }
})->with(['en', 'ar']);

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
            // A nested field ('rooms.*.room_id') is named in Arabic only: English
            // keeps the validator's own name, which shows its position.
            if (str_starts_with($key, 'attributes.') && str_contains($key, '*') && isset($arabic[$key])) {
                continue;
            }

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
        "/(?:CheckInOutException::for|HousekeepingException::because|self::fail)\\([^;]*?(?:,|=>|\\[)\\s*{$sentence}/s",
        "/\\\$(?:reasons|warnings)\\[[^;=]*\\]\\s*=\\s*\\[?\\s*{$sentence}/",
        "/->(?:subject|line|greeting|action)\\(\\s*{$sentence}/",
        "/\\bconst\\s+[A-Z_]+\\s*=\\s*{$sentence}[.!?]['\"]/",
        "/(?:'message'|\"message\")\\s*=>\\s*{$sentence}[.!?]['\"]/",
    ];

    $found = [];

    foreach (tcSources() as $path => $source) {
        if (tcUnder($path, array_keys(tcDeveloperOnly())) || tcUnder($path, tcPending())) {
            continue;
        }

        // The booking screens show these two services' RuntimeExceptions; elsewhere one is for developers.
        $shown = tcUnder($path, ['app/Services/BookingService.php', 'app/Services/BookingCancellationService.php'])
            ? [...$patterns, "/new\\s+RuntimeException\\(\\s*{$sentence}/"]
            : $patterns;

        foreach ($shown as $pattern) {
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
