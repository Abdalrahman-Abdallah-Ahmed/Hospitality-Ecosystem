<?php

namespace App\Services\Settings;

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Settings\Sections\AiConciergeSection;
use App\Services\Settings\Sections\CreditBudgetSection;
use App\Services\Settings\Sections\GeneralSection;
use App\Services\Settings\Sections\NotificationsSection;
use App\Services\Settings\Sections\OperationsSection;
use App\Services\Settings\Sections\SecuritySection;
use App\Services\Settings\Sections\VouchersSection;
use App\Support\Audit\EventLogger;
use App\Support\Settings\AccountSettings;
use App\Support\Settings\HotelSettings;
use App\Support\Settings\SettingsCatalog;
use App\Support\Settings\SettingsField;
use App\Support\Settings\SettingsSection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of settings (spec 039, research R1, R13). Validates against
 * the catalogue and the section's handler, stores inheritable values in the
 * level's `settings` JSON and hotel-only values in their column, all in one
 * transaction with the row locked, and records one `settings_updated` event
 * naming only the fields that changed.
 */
class SettingsWriter
{
    /** @var array<string, class-string<SettingsSectionHandler>> */
    private const HANDLERS = [
        'general' => GeneralSection::class,
        'operations' => OperationsSection::class,
        'ai_concierge' => AiConciergeSection::class,
        'credit_budget' => CreditBudgetSection::class,
        'vouchers' => VouchersSection::class,
        'notifications' => NotificationsSection::class,
        'security' => SecuritySection::class,
    ];

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $reset  field keys, or dotted sub-keys of objects
     * @param  bool  $fromServer  written by the server itself (a stored logo path): its server-only paths are allowed
     */
    public function update(Hotel|HotelGroup $subject, SettingsSection $section, array $values, array $reset = [], bool $fromServer = false): void
    {
        $level = $subject instanceof Hotel ? 'hotel' : 'account';
        $fields = SettingsCatalog::fieldsAt($section, $level);

        $this->checkKeys($fields, $level, $values, $reset, $fromServer);

        DB::transaction(function () use ($subject, $section, $level, $fields, $values, $reset) {
            $locked = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail(['id', 'settings']);
            $subject->setRawAttributes(['settings' => $locked->getRawOriginal('settings')] + $subject->getAttributes(), true);

            $handler = $this->handler($section);
            $from = $this->effective($subject, $section, $handler);
            $next = [];

            foreach ($values as $key => $value) {
                $next[$key] = $fields[$key]->mergeable && is_array($value)
                    ? SettingsField::merge((array) $from[$key], $value)
                    : $value;
            }

            $this->validate($fields, $next);

            if ($handler) {
                $values = $handler->before($subject, $values, $next);
            }

            $this->store($subject, $section, $level, $fields, $values, $reset);
            // `settings_updated` below is the one entry, columns included.
            EventLogger::withoutRecording(fn () => $subject->save());

            $to = $this->effective($subject, $section, $handler);
            $changes = [];

            foreach ($to as $key => $value) {
                if (($from[$key] ?? null) !== $value) {
                    $changes[$key] = ['from' => $from[$key] ?? null, 'to' => $value];
                }
            }

            if ($changes === []) {
                return;
            }

            $handler?->after($subject, $changes);

            $this->record($subject, $changes, [
                'level' => $level,
                'section' => $section->value,
                'reset' => $reset !== [],
            ]);
        });
    }

    /**
     * Puts starting values in a record that is about to be created, for those
     * that have to be in the row at once (spec 053: a new hotel's language,
     * which its default teams are named in). The caller saves it. A null value
     * is left out, so the record inherits it.
     *
     * @param  array<string, mixed>  $values
     */
    public function start(Hotel|HotelGroup $new, SettingsSection $section, array $values): void
    {
        $values = array_filter($values, fn (mixed $value) => $value !== null);

        if ($values === []) {
            return;
        }

        $level = $new instanceof Hotel ? 'hotel' : 'account';
        $fields = SettingsCatalog::fieldsAt($section, $level);

        $this->checkKeys($fields, $level, $values, [], false);
        $this->validate($fields, $values);
        $this->store($new, $section, $level, $fields, $values, []);
    }

    /**
     * An account-wide change affects every hotel of the account, so each one's
     * log gets an entry (spec 050, FR-018a), tied together by `change_id`.
     *
     * @param  array<string, array<string, mixed>>  $changes
     * @param  array<string, scalar|null>  $context
     */
    private function record(Hotel|HotelGroup $subject, array $changes, array $context): void
    {
        $record = fn (array $context) => EventLogger::record($subject, 'settings_updated', changes: $changes, context: $context);

        if ($subject instanceof Hotel) {
            $record($context);

            return;
        }

        $context['change_id'] = (string) Str::uuid7();
        $hotelIds = $subject->hotels()->pluck('id');

        // With no hotel there is still a row, one that no hotel sees.
        foreach ($hotelIds->isEmpty() ? [null] : $hotelIds as $hotelId) {
            TenantContext::runForHotel($hotelId, fn () => $record($context));
        }
    }

    /**
     * @param  array<string, SettingsField>  $fields
     * @param  array<string, mixed>  $values
     * @param  list<string>  $reset
     */
    private function checkKeys(array $fields, string $level, array $values, array $reset, bool $fromServer): void
    {
        $errors = [];

        foreach (array_keys($values) as $key) {
            if (! isset($fields[$key])) {
                $errors["values.{$key}"] = __('settings.errors.unknown_field', ['field' => $key]);
            } elseif ($fields[$key]->mergeable && ! $this->isObject($values[$key])) {
                $errors["values.{$key}"] = __('validation.array', ['attribute' => $key]);
            } elseif (! $fromServer && ($path = $fields[$key]->serverOnlyKey()) && Arr::has([$key => $values[$key]], $path)) {
                $errors["values.{$path}"] = __('settings.errors.server_only', ['field' => $path]);
            }
        }

        foreach ($reset as $path) {
            $key = strtok((string) $path, '.');

            if (! isset($fields[$key])) {
                $errors["reset.{$path}"] = __('settings.errors.unknown_field', ['field' => $path]);
            } elseif (! $fields[$key]->resettableAt($level)) {
                $errors["reset.{$path}"] = __('settings.errors.reset_hotel_only', ['field' => $key]);
            } elseif (array_key_exists($key, $values)) {
                $errors["reset.{$path}"] = __('settings.errors.set_and_reset', ['field' => $key]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, SettingsField>  $fields
     * @param  array<string, mixed>  $next
     */
    private function validate(array $fields, array $next): void
    {
        $rules = [];

        foreach (array_keys($next) as $key) {
            $rules += $fields[$key]->validationRules();
        }

        $validator = Validator::make($next, $rules);

        if ($validator->fails()) {
            throw ValidationException::withMessages(
                collect($validator->errors()->messages())->mapWithKeys(fn ($messages, $key) => ["values.{$key}" => $messages])->all(),
            );
        }
    }

    /**
     * @param  array<string, SettingsField>  $fields
     * @param  array<string, mixed>  $values
     * @param  list<string>  $reset
     */
    private function store(Hotel|HotelGroup $subject, SettingsSection $section, string $level, array $fields, array $values, array $reset): void
    {
        $settings = (array) ($subject->settings ?? []);
        $stored = (array) ($settings[$section->value] ?? []);

        foreach ($values as $key => $value) {
            $field = $fields[$key];

            if ($column = $field->columnAt($level)) {
                $subject->{$column} = $value;

                continue;
            }

            $stored[$key] = $field->mergeable && is_array($value)
                ? SettingsField::merge((array) ($stored[$key] ?? []), $value)
                : $value;
        }

        foreach ($reset as $path) {
            self::forget($stored, explode('.', (string) $path));
        }

        $settings[$section->value] = $stored;

        if ($stored === []) {
            unset($settings[$section->value]);
        }

        $subject->settings = $settings;
    }

    /** @return array<string, mixed> each field's effective value at the subject's level, the handler's derived ones included */
    private function effective(Hotel|HotelGroup $subject, SettingsSection $section, ?SettingsSectionHandler $handler): array
    {
        $resolved = $subject instanceof Hotel
            ? HotelSettings::for($subject)->section($section)
            : AccountSettings::for($subject)->section($section);

        return [...array_map(fn (array $field) => $field['value'], $resolved), ...($handler?->derived($subject) ?? [])];
    }

    /**
     * Removes a key by path, where a key may itself contain dots (a notice
     * kind such as `task.completed`): at each level the longest stored key
     * the path starts with is taken.
     *
     * @param  array<string, mixed>  $array
     * @param  list<string>  $segments
     */
    private static function forget(array &$array, array $segments): void
    {
        for ($length = count($segments); $length > 0; $length--) {
            $key = implode('.', array_slice($segments, 0, $length));

            if (! array_key_exists($key, $array)) {
                continue;
            }

            $rest = array_slice($segments, $length);

            if ($rest === []) {
                unset($array[$key]);
            } elseif (is_array($array[$key])) {
                self::forget($array[$key], $rest);

                if ($array[$key] === []) {
                    unset($array[$key]);
                }
            }

            return;
        }
    }

    /** A JSON object (or `{}`) as PHP decodes it: an array with string keys, or empty. */
    private function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function handler(SettingsSection $section): ?SettingsSectionHandler
    {
        $class = self::HANDLERS[$section->value] ?? null;

        return $class ? app($class) : null;
    }
}
