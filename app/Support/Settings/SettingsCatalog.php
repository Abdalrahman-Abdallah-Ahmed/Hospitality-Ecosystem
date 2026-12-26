<?php

namespace App\Support\Settings;

use App\Enums\BookingConfirmationMode;
use App\Enums\ConciergeTone;
use App\Support\Localization\Locale;
use App\Support\Money\Currencies;
use App\Support\Proactive\ProactiveSettings;
use Illuminate\Validation\Rule;

/**
 * Every setting the settings module knows (spec 039, data-model.md). The only
 * place a section's fields, rules, levels and defaults are declared: reads go
 * through HotelSettings / AccountSettings, writes through SettingsWriter.
 */
final class SettingsCatalog
{
    private const HEX_COLOR = 'regex:/^#[0-9A-Fa-f]{6}$/';

    /** @var array<string, array<string, SettingsField>> a pure declaration, so built once per process */
    private static array $built = [];

    /** @return array<string, SettingsField> */
    public static function fields(SettingsSection $section): array
    {
        return self::$built[$section->value] ??= self::build($section);
    }

    /** @return array<string, SettingsField> */
    private static function build(SettingsSection $section): array
    {
        $fields = match ($section) {
            SettingsSection::GENERAL => self::general(),
            SettingsSection::OPERATIONS => self::operations(),
            SettingsSection::AI_CONCIERGE => self::aiConcierge(),
            SettingsSection::BOOKINGS => self::bookings(),
            SettingsSection::CREDIT_BUDGET => self::creditBudget(),
            SettingsSection::INVOICE => self::invoice(),
            SettingsSection::VOUCHERS => self::vouchers(),
            SettingsSection::NOTIFICATIONS => self::notifications(),
            SettingsSection::SECURITY => [
                // Every admin of the account, the owner included, must enrol (FR-038).
                new SettingsField('require_two_factor_for_admins', ['' => ['required', 'boolean']], levels: ['account'], inheritable: false, default: false),
            ],
            default => [],
        };

        $keyed = [];

        foreach ($fields as $field) {
            $keyed[$field->key] = $field;
        }

        return $keyed;
    }

    /** @return array<string, SettingsField> the section's fields at one level */
    public static function fieldsAt(SettingsSection $section, string $level): array
    {
        return array_filter(self::fields($section), fn (SettingsField $field) => $field->hasLevel($level));
    }

    public static function field(SettingsSection $section, string $key): ?SettingsField
    {
        return self::fields($section)[$key] ?? null;
    }

    /** @return list<SettingsField> */
    private static function general(): array
    {
        return [
            new SettingsField('branding', [
                '' => ['array'],
                'primary_color' => ['nullable', 'string', self::HEX_COLOR],
                'secondary_color' => ['nullable', 'string', self::HEX_COLOR],
                'logo_path' => ['nullable', 'string', 'max:255'],
            ], default: [], mergeable: true, serverOnly: 'logo_path'),
            new SettingsField('language', ['' => ['required', 'string', Rule::in(Locale::SUPPORTED)]], default: Locale::DEFAULT),
            new SettingsField('currency', ['' => ['required', 'string', Rule::in(Currencies::codes())]], levels: ['hotel'], inheritable: false, column: 'currency'),
            // Beside the hotel's own (spec 052): Hotel::currencies().
            new SettingsField('accepted_currencies', [
                '' => ['present', 'array'],
                '*' => ['required', 'string', 'distinct', Rule::in(Currencies::codes())],
            ], levels: ['hotel'], inheritable: false, default: [], column: 'accepted_currencies'),
            new SettingsField('timezone', ['' => ['required', 'string', 'timezone']], levels: ['hotel'], inheritable: false, column: 'timezone'),
            // The account's own values: they pre-fill a new hotel and never
            // change an existing one (FR-005a).
            new SettingsField('default_currency', ['' => ['required', 'string', Rule::in(Currencies::codes())]], levels: ['account'], inheritable: false, accountColumn: 'default_currency'),
            new SettingsField('default_timezone', ['' => ['required', 'string', 'timezone']], levels: ['account'], inheritable: false, accountColumn: 'default_timezone'),
        ];
    }

    /** @return list<SettingsField> */
    private static function operations(): array
    {
        $hotelColumn = fn (string $key, array $rules) => new SettingsField($key, ['' => $rules], levels: ['hotel'], inheritable: false, column: $key);

        return [
            $hotelColumn('housekeeping_team_id', ['nullable', 'uuid']),
            $hotelColumn('cleaning_task_category_id', ['nullable', 'uuid']),
            $hotelColumn('inspection_task_category_id', ['nullable', 'uuid']),
            $hotelColumn('maintenance_team_id', ['nullable', 'uuid']),
            $hotelColumn('maintenance_task_category_id', ['nullable', 'uuid']),
            $hotelColumn('inspection_required', ['required', 'boolean']),
            $hotelColumn('guest_memories_enabled', ['required', 'boolean']),
        ];
    }

    /**
     * Activity bookings made on WhatsApp, and what guests are told about any
     * booking (spec 048). The two switches cover booking updates only:
     * reminders, offers and request notices keep their own rules.
     *
     * @return list<SettingsField>
     */
    private static function bookings(): array
    {
        $switch = fn (string $key) => new SettingsField($key, ['' => ['required', 'boolean']], levels: ['hotel'], inheritable: false, default: true);

        return [
            new SettingsField('confirmation_mode', ['' => ['required', Rule::enum(BookingConfirmationMode::class)]], levels: ['hotel'], inheritable: false, default: BookingConfirmationMode::INSTANT->value),
            $switch('guest_whatsapp_updates'),
            $switch('guest_email_updates'),
        ];
    }

    /**
     * Stored and returned only (FR-024): no document reads them yet.
     *
     * @return list<SettingsField>
     */
    private static function invoice(): array
    {
        $text = fn (int $max) => ['' => ['nullable', 'string', "max:{$max}"]];

        return [
            new SettingsField('number_prefix', $text(20)),
            // The hotel's own sequence: never inherited.
            new SettingsField('next_number', ['' => ['required', 'integer', 'min:1']], levels: ['hotel'], inheritable: false, default: 1),
            new SettingsField('legal_name', $text(120)),
            new SettingsField('tax_id', $text(60)),
            new SettingsField('footer_text', $text(1000)),
            new SettingsField('logo_path', ['' => ['nullable', 'string', 'max:255']], serverOnly: ''),
        ];
    }

    /** @return list<SettingsField> */
    private static function notifications(): array
    {
        return [
            // {kind: {enabled?, email_default?}}, checked by NotificationsSection.
            new SettingsField('kinds', ['' => ['array']], default: [], mergeable: true),
        ];
    }

    /** @return list<SettingsField> */
    private static function vouchers(): array
    {
        return [
            new SettingsField('auto_send_on_confirmation', ['' => ['required', 'boolean']], levels: ['hotel'], inheritable: false, default: false),
            // Written to the templates by VouchersSection, never stored here.
            new SettingsField('default_templates', [
                '' => ['array'],
                '*' => ['nullable', 'uuid'],
            ], levels: ['hotel'], inheritable: false),
        ];
    }

    /** @return list<SettingsField> */
    private static function creditBudget(): array
    {
        return [
            // {hotel_id: credits}. Sent in part and laid over what is stored by
            // CreditBudgetSection; a null removes a hotel's limit.
            new SettingsField('hotel_limits', [
                '' => ['array'],
                '*' => ['nullable', 'integer', 'min:1'],
            ], levels: ['account'], inheritable: false, default: []),
            // Percentages of the period's credits used at which the owner is
            // told (FR-048). Unset: today's 80 %. Running out is always told.
            new SettingsField('alert_levels', [
                '' => ['nullable', 'array', 'min:1', 'max:3', 'list'],
                '*' => ['integer', 'between:1,99', 'distinct'],
            ], levels: ['account'], inheritable: false),
        ];
    }

    /** @return list<SettingsField> */
    private static function aiConcierge(): array
    {
        $text = fn (int $max) => ['' => ['nullable', 'string', "max:{$max}"]];

        return [
            new SettingsField('assistant_name', $text(60)),
            new SettingsField('tone', ['' => ['required', Rule::enum(ConciergeTone::class)]], default: ConciergeTone::FRIENDLY->value),
            new SettingsField('greeting', $text(300)),
            new SettingsField('sign_off', $text(300)),
            new SettingsField('reply_languages', [
                '' => ['required', 'array', 'min:1', 'list'],
                '*' => ['string', Rule::in(Locale::SUPPORTED), 'distinct'],
            ], default: Locale::SUPPORTED),
            new SettingsField('working_hours', [
                '' => ['nullable', 'array'],
                'days' => ['required_with:working_hours', 'array', 'min:1'],
                'days.*' => ['integer', 'between:1,7', 'distinct'],
                'start' => ['required_with:working_hours', 'date_format:H:i'],
                'end' => ['required_with:working_hours', 'date_format:H:i'],
            ]),
            new SettingsField('after_hours_message', $text(500)),
            // A team is the hotel's own: never inherited from the account.
            new SettingsField('handoff_team_id', ['' => ['nullable', 'uuid']], levels: ['hotel'], inheritable: false),
            new SettingsField('cap_holding_message', $text(500)),
            new SettingsField('daily_message_cap', ['' => ['nullable', 'integer', 'min:1']]),
            // Validated as a whole after merging, by AiConciergeSection.
            new SettingsField('proactive', ['' => ['array']], default: ProactiveSettings::defaults(), mergeable: true),
        ];
    }
}
