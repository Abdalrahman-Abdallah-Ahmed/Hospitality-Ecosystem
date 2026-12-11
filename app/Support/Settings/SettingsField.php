<?php

namespace App\Support\Settings;

/**
 * One setting in the catalogue (spec 039, data-model.md).
 *
 * - Inheritable fields live in the `settings` JSON of the account and the
 *   hotel; a key absent at a level is not set there (research R1).
 * - A field with a `column` is a hotel's own value in that `hotels` column,
 *   or with an `accountColumn` an account's own value in `hotel_groups`.
 * - Any other non-inheritable field lives in the JSON of its only level.
 * - `rules` are keyed by path relative to the field; '' is the field itself.
 * - A mergeable field is an object: a partial write is laid over the value
 *   it already has, the way proactive settings always were.
 */
final readonly class SettingsField
{
    /**
     * @param  array<string, list<mixed>>  $rules
     * @param  list<'account'|'hotel'>  $levels
     */
    public function __construct(
        public string $key,
        public array $rules,
        public array $levels = ['account', 'hotel'],
        public bool $inheritable = true,
        public mixed $default = null,
        public ?string $column = null,
        public ?string $accountColumn = null,
        public bool $mergeable = false,
        // A path inside the field ('' for the whole field) that only the
        // server writes, such as a stored logo: refused when a client sends it.
        public ?string $serverOnly = null,
    ) {}

    /** The dotted key the server writes, from the section's root. */
    public function serverOnlyKey(): ?string
    {
        return $this->serverOnly === null ? null : rtrim("{$this->key}.{$this->serverOnly}", '.');
    }

    public function hasLevel(string $level): bool
    {
        return in_array($level, $this->levels, true);
    }

    /** Stored in a column at that level, not in the settings JSON. */
    public function columnAt(string $level): ?string
    {
        return $level === 'hotel' ? $this->column : $this->accountColumn;
    }

    /** Whether a hotel's value can be removed so the account value applies. */
    public function resettableAt(string $level): bool
    {
        if ($this->columnAt($level) !== null) {
            return false;
        }

        return $level === 'account' || $this->inheritable;
    }

    /**
     * `$changes` laid over `$base`, recursively for objects; a list replaces
     * the list it lands on, as a whole.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $changes
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $changes): array
    {
        foreach ($changes as $key => $value) {
            $base[$key] = is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null)
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * The rules as Laravel expects them, for a value validated under its key.
     *
     * @return array<string, list<mixed>>
     */
    public function validationRules(): array
    {
        $rules = [];

        foreach ($this->rules as $path => $fieldRules) {
            $rules[$path === '' ? $this->key : "{$this->key}.{$path}"] = $fieldRules;
        }

        return $rules;
    }
}
