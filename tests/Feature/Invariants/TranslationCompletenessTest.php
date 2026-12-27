<?php

use App\Enums\BookingEndCause;
use App\Enums\BookingStatus;
use App\Enums\CleaningReason;
use App\Enums\EscalationRequestType;
use App\Enums\EvidenceLevel;
use App\Enums\HousekeepingKind;
use App\Enums\HousekeepingStatusesEnum;
use App\Enums\Permission;
use App\Enums\ReservationStatus;
use App\Enums\StayStatus;
use App\Support\Audit\HistorySubjects;
use App\Support\Localization\Labels;
use App\Support\Localization\Words;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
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
        'app/Exceptions/PendingConfirmationChangedException.php',
        'app/Http/Controllers/AiPlatform/',
        'app/Http/Controllers/ImportExport/',
        'app/Http/Controllers/Recommendations/',
        'app/Http/Controllers/Superadmin/',
        'app/Http/Requests/ConfirmReservationImportPreviewRequest.php',
        'app/Http/Requests/RecommendationIndexRequest.php',
        'app/Http/Requests/Superadmin/',
        'app/Jobs/',
        'app/Services/Ai/',
        'app/Services/Exports/',
        'app/Services/RecommendationDeliveryService.php',
        'app/Services/RecommendationOutcomeService.php',
        'app/Services/Recommendations/',
        'app/Services/Superadmin/',
        'app/Support/Import/',
        'app/Support/Sales/',
    ];
}

/** Text for developers and operators, which stays English (path => why). */
function tcDeveloperOnly(): array
{
    return [
        'app/Evals/' => 'the evaluation harness, run from the command line',
        'app/Console/' => 'command line output',
        'app/Models/CreditEntry.php' => 'the append-only guard of the credit ledger',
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

/**
 * Every event name the code records: each audited model's own three and the ones
 * its eventVerbFor() gives, and those passed to the logger by hand. A verb
 * recorded by hand is checked under whichever record has it, since the source
 * does not say which model the variable holds.
 *
 * @return array{names: list<string>, verbs: list<string>}
 */
function tcRecordedEvents(): array
{
    $names = ['refused', 'failed', 'run.completed', 'pitch.offered', 'pitch.accepted', 'pitch.declined', 'pitch.no_answer', 'proactive.sent', 'proactive.skipped'];
    $verbs = ['approved', 'rejected_by_admin', 'sent', 'skipped', 'failed'];

    foreach (recordedModels() as $class) {
        $model = Str::snake(class_basename($class));
        $source = file_get_contents((new ReflectionClass($class))->getFileName());
        $own = preg_match('/function eventVerbFor\(.*?\n    \}/s', $source, $body) ? $body[0] : '';
        preg_match_all("/(?:=>|return) '([a-z_]+)'/", $own, $matches);

        array_push($names, ...array_map(fn (string $verb) => "{$model}.{$verb}", ['created', 'updated', 'deleted', ...$matches[1]]));
    }

    foreach (tcSources() as $source) {
        preg_match_all("/EventLogger::record\([^,;]+,\s*(?:\\$[\w>-]+ \? )?'([a-z_]+)'(?: : '([a-z_]+)')?/", $source, $byHand);
        preg_match_all("/recordPlatform\('([a-z_.]+)'/", $source, $platform);
        preg_match_all("/'(platform\.[a-z_.]+)'/", $source, $platformLiterals);
        preg_match_all("/->audit\(\\$\w+, '([a-z_]+)'/", $source, $subscription);

        array_push($verbs, ...array_filter([...$byHand[1], ...$byHand[2]]));
        array_push($names, ...$platform[1], ...$platformLiterals[1], ...array_map(fn (string $verb) => "billing.{$verb}", $subscription[1]));
    }

    foreach (['reservations', 'bookings', 'guests', 'activities'] as $module) {
        array_push($names, "hotel.{$module}_exported", "hotel.{$module}_export_refused");
    }

    return ['names' => array_values(array_unique($names)), 'verbs' => array_values(array_unique($verbs))];
}

it('names every permission, record type and recorded event in both languages', function (string $locale) {
    ['names' => $events, 'verbs' => $verbs] = tcRecordedEvents();
    $named = array_keys(Arr::dot(require lang_path("{$locale}/labels.php")));

    $missing = array_values(array_diff([
        ...array_map(fn (Permission $permission) => "permissions.{$permission->action()}", Permission::cases()),
        ...array_map(fn (Permission $permission) => "permission_groups.{$permission->group()}", Permission::cases()),
        ...array_map(fn (string $slug) => "subjects.{$slug}", HistorySubjects::slugs()),
        ...array_map(fn (string $event) => "events.{$event}", $events),
    ], $named));

    foreach ($verbs as $verb) {
        if (preg_grep("/^events\.\w+\.{$verb}$/", $named) === []) {
            $missing[] = "events.*.{$verb}";
        }
    }

    // Enough to show the source was read.
    expect(count($events))->toBeGreaterThan(130)
        ->and(count($verbs))->toBeGreaterThan(30)
        ->and($missing)->toBe([]);
})->with(['en', 'ar']);

it('names every field the activity log records, and its values', function () {
    $fields = array_keys((require lang_path('ar/labels.php'))['fields']);
    app()->setLocale('ar');
    $missing = [];

    foreach (recordedModels() as $class) {
        $model = new $class;
        $recorded = [...$model->eventLoggedAttributes(), ...$model->eventNameOnlyAttributes()];

        array_push($missing, ...array_diff($recorded, $fields));

        foreach (array_intersect_key($model->getCasts(), array_flip($recorded)) as $enum) {
            if (is_subclass_of($enum, BackedEnum::class)) {
                // A value with no Arabic name shows its code in words; the evidence levels are codes in both.
                array_push($missing, ...array_map(
                    fn (BackedEnum $case) => $enum.'::'.$case->name,
                    array_filter($enum::cases(), fn (BackedEnum $case) => $enum !== EvidenceLevel::class && ! isArabic(Labels::enum($case))),
                ));
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([]);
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

    foreach ($files('en') as $file) {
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
