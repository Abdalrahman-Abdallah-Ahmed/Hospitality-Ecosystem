<?php

namespace App\Services\Settings;

use App\Enums\NotificationKind;
use App\Http\Resources\Settings\SettingsSectionResource;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Services\Billing\CreditStatement;
use App\Services\Billing\HotelCreditBudget;
use App\Services\Concierge\DailyAiMessageCap;
use App\Services\Concierge\StaffHours;
use App\Services\Settings\Sections\VouchersSection;
use App\Support\Settings\AccountSettings;
use App\Support\Settings\HotelSettings;
use App\Support\Settings\SettingsSection;

/**
 * What a settings section shows (spec 039): its fields in the envelope, plus
 * the read-only extras some sections add.
 */
class SettingsSectionView
{
    public function __construct(
        private readonly DailyAiMessageCap $dailyAiCap,
        private readonly StaffHours $staffHours,
        private readonly HotelCreditBudget $creditBudget,
        private readonly CreditStatement $creditStatements,
    ) {}

    public function hotel(Hotel $hotel, SettingsSection $section): SettingsSectionResource
    {
        return SettingsSectionResource::fromFields(HotelSettings::for($hotel)->section($section), $this->hotelExtras($hotel, $section));
    }

    public function account(HotelGroup $account, SettingsSection $section, User $viewer): SettingsSectionResource
    {
        $fields = AccountSettings::for($account)->section($section);

        // An admin other than the owner never sees the limits of hotels they don't reach (FR-044).
        if ($section === SettingsSection::CREDIT_BUDGET && ! $viewer->isOwner()) {
            $fields['hotel_limits']['value'] = array_intersect_key(
                (array) $fields['hotel_limits']['value'],
                array_flip($viewer->reachableHotelIds() ?? []),
            );
        }

        return SettingsSectionResource::fromFields($fields, $this->accountExtras($account, $section, $viewer));
    }

    /** @return array<string, mixed> */
    private function hotelExtras(Hotel $hotel, SettingsSection $section): array
    {
        return match ($section) {
            // Today's AI messages against the cap (FR-021), and a handoff team
            // that no longer exists or was switched off.
            SettingsSection::AI_CONCIERGE => [
                'usage' => [
                    'ai_messages_today' => $this->dailyAiCap->used($hotel),
                    'daily_message_cap' => $this->dailyAiCap->cap($hotel),
                ],
                'handoff_team_missing' => HotelSettings::for($hotel)->get('ai_concierge.handoff_team_id') !== null
                    && $this->staffHours->handoffTeamId($hotel) === null,
            ],
            // Each hotel notice kind, with where each choice comes from (FR-025).
            SettingsSection::NOTIFICATIONS => ['kinds' => $this->kinds(
                fn (NotificationKind $kind, string $property) => HotelSettings::for($hotel)->kindSetting($kind, $property),
            )],
            // The default template per language lives on the templates (FR-050).
            SettingsSection::VOUCHERS => [
                'default_templates' => ['value' => VouchersSection::defaults($hotel), 'source' => 'hotel'],
            ],
            default => [],
        };
    }

    /**
     * The hotel notice kinds as the settings screen lists them. A value of
     * null means the platform default applies (`default_enabled`,
     * `default_email`).
     *
     * @param  callable(NotificationKind, string): array{value: ?bool, source: string}  $setting
     * @return list<array<string, mixed>>
     */
    private function kinds(callable $setting): array
    {
        return collect(NotificationKind::cases())
            ->filter(fn (NotificationKind $kind) => $kind->scope() === 'hotel')
            ->map(fn (NotificationKind $kind) => [
                'kind' => $kind->value,
                'mandatory' => $kind->mandatory(),
                'has_mail' => $kind->hasMail(),
                'enabled' => $setting($kind, 'enabled'),
                'email_default' => $kind->hasMail() ? $setting($kind, 'email_default') : null,
                'default_email' => $kind->emailByDefault(),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function accountExtras(HotelGroup $account, SettingsSection $section, User $viewer): array
    {
        if ($section === SettingsSection::NOTIFICATIONS) {
            $settings = AccountSettings::for($account);

            return ['kinds' => $this->kinds(fn (NotificationKind $kind, string $property) => $settings->kindSetting($kind, $property))];
        }

        if ($section !== SettingsSection::CREDIT_BUDGET) {
            return [];
        }

        // An admin other than the owner sees only the hotels they reach (FR-044).
        $hotels = $account->hotels()->orderBy('name')
            ->when(! $viewer->isOwner(), fn ($query) => $query->whereIn('id', $viewer->reachableHotelIds() ?? []))
            ->get();

        return [
            'hotels' => $hotels->map(fn (Hotel $hotel) => [
                'hotel_id' => $hotel->getKey(),
                'hotel_name' => $hotel->name,
                'limit' => $this->creditBudget->limit($hotel),
                'used' => $this->creditBudget->used($hotel),
            ])->all(),
            'period_started_at' => $this->creditStatements->periodStart($account->getKey())->toIso8601String(),
        ];
    }
}
