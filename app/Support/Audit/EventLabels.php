<?php

namespace App\Support\Audit;

use App\Enums\BookingConfirmationMode;
use App\Enums\BookingUpdateKind;
use App\Enums\BookingUpdateOutcome;
use App\Enums\BookingUpdateStatus;
use App\Enums\ConciergeTone;
use App\Enums\GuestNoticeChannel;
use App\Enums\GuestNoticeReason;
use App\Enums\GuestNoticeStatus;
use App\Enums\ImportStatus;
use App\Enums\VoucherLanguage;
use App\Models\EventLog;
use App\Models\RecommendationOutcome;
use App\Support\Localization\Labels;
use BackedEnum;

/**
 * An entry's names in the reader's language (spec 053, FR-017), worked out when
 * it is read, so the stored row never changes and old entries are covered. No
 * query: a value's enum comes from the subject model's casts.
 */
class EventLabels
{
    /**
     * Named events whose fields are not columns of their subject.
     *
     * @var array<string, array<string, class-string<BackedEnum>>>
     */
    private const BY_EVENT = [
        'booking.guest_notified' => [
            'kind' => BookingUpdateKind::class,
            'status' => BookingUpdateStatus::class,
            'whatsapp' => BookingUpdateOutcome::class,
            'email' => BookingUpdateOutcome::class,
        ],
        'task.guest_notified' => [
            'status' => GuestNoticeStatus::class,
            'channel' => GuestNoticeChannel::class,
            'reason' => GuestNoticeReason::class,
        ],
        'hotel.reservations_imported' => ['status' => ImportStatus::class],
    ];

    /** Settings are stored as JSON, so no model casts them. */
    private const SETTINGS = [
        'confirmation_mode' => BookingConfirmationMode::class,
        'language' => VoucherLanguage::class,
        'tone' => ConciergeTone::class,
    ];

    /** @var array<string, array<string, string>> casts by model class */
    private static array $casts = [];

    /**
     * @param  array<string, mixed>|null  $changes  the changes this reader is shown
     * @param  list<string>  $otherFields  fields named without their values
     * @return array{event: string, reason: ?string, fields: object, values: object}
     */
    public static function for(EventLog $entry, ?array $changes, array $otherFields): array
    {
        $changes ??= [];
        $fields = [];
        $values = [];

        foreach ([...array_keys($changes), ...$otherFields] as $field) {
            $fields[$field] = Labels::field((string) $field);
        }

        foreach ($changes as $field => $change) {
            if ($named = self::values(self::enumFor($entry, (string) $field), $change)) {
                $values[$field] = $named;
            }
        }

        return [
            'event' => Labels::event($entry->event_type),
            'reason' => Labels::reason($entry->reason),
            // Objects, so an empty one is still {} in JSON.
            'fields' => (object) $fields,
            'values' => (object) $values,
        ];
    }

    /**
     * @param  class-string<BackedEnum>|null  $enum
     * @return array<string, string>
     */
    private static function values(?string $enum, mixed $change): array
    {
        if ($enum === null) {
            return [];
        }

        $isDiff = is_array($change) && (array_key_exists('from', $change) || array_key_exists('to', $change));
        $named = [];

        foreach ($isDiff ? [$change['from'] ?? null, $change['to'] ?? null] : [$change] as $value) {
            if (is_string($value) && $case = $enum::tryFrom($value)) {
                $named[$value] = Labels::enum($case);
            }
        }

        return $named;
    }

    /** @return class-string<BackedEnum>|null */
    private static function enumFor(EventLog $entry, string $field): ?string
    {
        if (isset(self::BY_EVENT[$entry->event_type])) {
            return self::BY_EVENT[$entry->event_type][$field] ?? null;
        }

        if (str_ends_with($entry->event_type, '.settings_updated')) {
            return self::SETTINGS[$field] ?? null;
        }

        // An answered pitch carries its outcome's changes on the recommendation.
        $model = str_starts_with($entry->event_type, 'pitch.') ? RecommendationOutcome::class : $entry->subject_type;
        $cast = self::castsOf($model)[$field] ?? null;

        return is_string($cast) && is_subclass_of($cast, BackedEnum::class) ? $cast : null;
    }

    /** @return array<string, string> */
    private static function castsOf(?string $model): array
    {
        if ($model === null || ! class_exists($model)) {
            return [];
        }

        return self::$casts[$model] ??= (new $model)->getCasts();
    }
}
