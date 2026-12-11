<?php

namespace App\Support\Settings;

use App\Enums\NotificationKind;
use App\Models\HotelGroup;

/**
 * The account level of the settings (spec 039): the defaults its hotels
 * inherit, and the account's own values (credit budget, security, default
 * currency and timezone). Sources are `account` or `default`.
 */
final class AccountSettings
{
    private function __construct(private readonly HotelGroup $account) {}

    public static function for(HotelGroup $account): self
    {
        return new self($account);
    }

    /** A value by `section.field[.sub…]`. */
    public function get(string $dottedKey): mixed
    {
        [$section, $key, $rest] = self::split($dottedKey);
        $value = $this->field($section, $key)['value'];

        return $rest === null ? $value : data_get($value, $rest);
    }

    /**
     * @return array<string, array{value: mixed, source: 'account'|'default'}>
     */
    public function section(SettingsSection $section): array
    {
        $fields = [];

        foreach (SettingsCatalog::fieldsAt($section, 'account') as $key => $field) {
            $fields[$key] = $this->resolve($section, $field);
        }

        return $fields;
    }

    /** @return array{value: mixed, source: 'account'|'default'} */
    public function field(SettingsSection $section, string $key): array
    {
        $field = SettingsCatalog::field($section, $key);

        return $field ? $this->resolve($section, $field) : ['value' => null, 'source' => 'default'];
    }

    /** @return array{value: mixed, source: 'account'|'default'} */
    private function resolve(SettingsSection $section, SettingsField $field): array
    {
        if ($column = $field->accountColumn) {
            return ['value' => $this->account->{$column}, 'source' => 'account'];
        }

        $stored = (array) ($this->account->settings[$section->value] ?? []);

        if (! array_key_exists($field->key, $stored)) {
            return ['value' => $field->default, 'source' => 'default'];
        }

        $value = $field->mergeable && is_array($stored[$field->key])
            ? SettingsField::merge((array) $field->default, $stored[$field->key])
            : $stored[$field->key];

        return ['value' => $value, 'source' => 'account'];
    }

    /**
     * One property of one notice kind as the account set it, or the default
     * (null value).
     *
     * @return array{value: ?bool, source: 'account'|'default'}
     */
    public function kindSetting(NotificationKind $kind, string $property): array
    {
        $value = $this->get('notifications.kinds')[$kind->value][$property] ?? null;

        return $value !== null
            ? ['value' => (bool) $value, 'source' => 'account']
            : ['value' => null, 'source' => 'default'];
    }

    /**
     * @return array{0: SettingsSection, 1: string, 2: ?string}
     */
    public static function split(string $dottedKey): array
    {
        $parts = explode('.', $dottedKey, 3);

        return [SettingsSection::from($parts[0]), $parts[1], $parts[2] ?? null];
    }
}
