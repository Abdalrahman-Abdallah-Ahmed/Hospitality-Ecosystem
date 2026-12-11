<?php

namespace App\Support\Settings;

use App\Enums\NotificationKind;
use App\Models\Hotel;

/**
 * A hotel's effective settings (spec 039, research R2): platform default,
 * then the account's value, then the hotel's own, for inheritable fields;
 * the hotel's column (or its own JSON) for hotel-only fields.
 *
 * Not memoized: resolving is a few array merges on rows already loaded, and
 * a cache per model instance would go stale whenever a test or a writer
 * changes the attributes.
 */
final class HotelSettings
{
    private function __construct(private readonly Hotel $hotel) {}

    public static function for(Hotel $hotel): self
    {
        return new self($hotel);
    }

    /** A value by `section.field[.sub…]`. */
    public function get(string $dottedKey): mixed
    {
        [$section, $key, $rest] = AccountSettings::split($dottedKey);
        $value = $this->field($section, $key)['value'];

        return $rest === null ? $value : data_get($value, $rest);
    }

    public function source(string $dottedKey): string
    {
        [$section, $key] = AccountSettings::split($dottedKey);

        return $this->field($section, $key)['source'];
    }

    /**
     * @return array<string, array{value: mixed, source: 'hotel'|'account'|'default', account_value?: mixed}>
     */
    public function section(SettingsSection $section): array
    {
        $fields = [];

        foreach (SettingsCatalog::fieldsAt($section, 'hotel') as $key => $field) {
            $fields[$key] = $this->resolve($section, $field);
        }

        return $fields;
    }

    /**
     * @return array{value: mixed, source: 'hotel'|'account'|'default', account_value?: mixed}
     */
    public function field(SettingsSection $section, string $key): array
    {
        $field = SettingsCatalog::field($section, $key);

        return $field && $field->hasLevel('hotel')
            ? $this->resolve($section, $field)
            : ['value' => null, 'source' => 'default'];
    }

    /**
     * @return array{value: mixed, source: 'hotel'|'account'|'default', account_value?: mixed}
     */
    private function resolve(SettingsSection $section, SettingsField $field): array
    {
        if ($column = $field->column) {
            return ['value' => $this->hotel->{$column}, 'source' => 'hotel'];
        }

        $stored = (array) ($this->hotel->settings[$section->value] ?? []);

        if (! $field->inheritable) {
            return array_key_exists($field->key, $stored)
                ? ['value' => $this->overlay($field, $field->default, $stored[$field->key]), 'source' => 'hotel']
                : ['value' => $field->default, 'source' => 'default'];
        }

        // What the hotel gets on reset: the account's value, or the default.
        $inherited = $this->hotel->hotelGroup
            ? AccountSettings::for($this->hotel->hotelGroup)->field($section, $field->key)
            : ['value' => $field->default, 'source' => 'default'];

        if (! array_key_exists($field->key, $stored)) {
            return [...$inherited, 'account_value' => $inherited['value']];
        }

        return [
            'value' => $this->overlay($field, $inherited['value'], $stored[$field->key]),
            'source' => 'hotel',
            'account_value' => $inherited['value'],
        ];
    }

    /** The hotel's own stored value by `section.field[.sub…]`, never an inherited one. */
    public function own(string $dottedKey): mixed
    {
        return data_get((array) $this->hotel->settings, $dottedKey);
    }

    /** Whether the hotel uses this notice kind (FR-028). Mandatory kinds always. */
    public function kindEnabled(NotificationKind $kind): bool
    {
        return $kind->mandatory() || $this->kindSetting($kind, 'enabled')['value'] !== false;
    }

    /** The hotel's email default for a kind, for users who have not chosen (FR-025). */
    public function emailDefault(NotificationKind $kind): ?bool
    {
        if (! $kind->hasMail()) {
            return null;
        }

        return $kind->mandatory() ? true : ($this->kindSetting($kind, 'email_default')['value'] ?? $kind->emailByDefault());
    }

    /**
     * One property of one notice kind, with where it comes from: the hotel,
     * its account, or the default (null value).
     *
     * @return array{value: ?bool, source: 'hotel'|'account'|'default'}
     */
    public function kindSetting(NotificationKind $kind, string $property): array
    {
        $hotel = $this->hotel->settings['notifications']['kinds'][$kind->value][$property] ?? null;

        if ($hotel !== null) {
            return ['value' => (bool) $hotel, 'source' => 'hotel'];
        }

        return $this->hotel->hotelGroup
            ? AccountSettings::for($this->hotel->hotelGroup)->kindSetting($kind, $property)
            : ['value' => null, 'source' => 'default'];
    }

    private function overlay(SettingsField $field, mixed $base, mixed $value): mixed
    {
        return $field->mergeable && is_array($value)
            ? SettingsField::merge((array) $base, $value)
            : $value;
    }
}
