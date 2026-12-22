<?php

namespace App\Support\Settings;

use App\Enums\Permission;

/**
 * A group of settings (spec 039). Hotel sections are gated by their own
 * Permission cases; the account-only ones (credit budget, security) control
 * spend and access, so they have none and stay with the owner.
 */
enum SettingsSection: string
{
    case GENERAL = 'general';
    case OPERATIONS = 'operations';
    case AI_CONCIERGE = 'ai_concierge';
    case BOOKINGS = 'bookings';
    case INVOICE = 'invoice';
    case VOUCHERS = 'vouchers';
    case NOTIFICATIONS = 'notifications';
    case CREDIT_BUDGET = 'credit_budget';
    case SECURITY = 'security';

    /** @return list<'account'|'hotel'> */
    public function levels(): array
    {
        return match ($this) {
            self::CREDIT_BUDGET, self::SECURITY => ['account'],
            self::OPERATIONS, self::BOOKINGS, self::VOUCHERS => ['hotel'],
            default => ['account', 'hotel'],
        };
    }

    public function hasLevel(string $level): bool
    {
        return in_array($level, $this->levels(), true);
    }

    public function viewPermission(): ?Permission
    {
        return match ($this) {
            self::GENERAL => Permission::GENERAL_SETTINGS_VIEW,
            self::OPERATIONS => Permission::OPERATIONS_SETTINGS_VIEW,
            self::AI_CONCIERGE => Permission::AI_CONCIERGE_SETTINGS_VIEW,
            self::BOOKINGS => Permission::BOOKING_SETTINGS_VIEW,
            self::INVOICE => Permission::INVOICE_SETTINGS_VIEW,
            self::VOUCHERS => Permission::VOUCHER_SETTINGS_VIEW,
            self::NOTIFICATIONS => Permission::NOTIFICATION_SETTINGS_VIEW,
            self::CREDIT_BUDGET, self::SECURITY => null,
        };
    }

    public function updatePermission(): ?Permission
    {
        return match ($this) {
            self::GENERAL => Permission::GENERAL_SETTINGS_UPDATE,
            self::OPERATIONS => Permission::OPERATIONS_SETTINGS_UPDATE,
            self::AI_CONCIERGE => Permission::AI_CONCIERGE_SETTINGS_UPDATE,
            self::BOOKINGS => Permission::BOOKING_SETTINGS_UPDATE,
            self::INVOICE => Permission::INVOICE_SETTINGS_UPDATE,
            self::VOUCHERS => Permission::VOUCHER_SETTINGS_UPDATE,
            self::NOTIFICATIONS => Permission::NOTIFICATION_SETTINGS_UPDATE,
            self::CREDIT_BUDGET, self::SECURITY => null,
        };
    }

    public function label(): string
    {
        return __("settings.sections.{$this->value}.label");
    }

    /** @return list<self> */
    public static function forLevel(string $level): array
    {
        return array_values(array_filter(self::cases(), fn (self $section) => $section->hasLevel($level)));
    }
}
