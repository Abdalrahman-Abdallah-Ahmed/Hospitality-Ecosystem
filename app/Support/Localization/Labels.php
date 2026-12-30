<?php

namespace App\Support\Localization;

use App\Enums\Permission;
use BackedEnum;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * The names the backend sends beside its codes (spec 053, research R5), from
 * lang/{en,ar}/labels.php in the request's language. The codes themselves never
 * change. A name nobody wrote falls back to the code in words, never a blank.
 */
class Labels
{
    /** What a permission allows, e.g. "View"; its group says on what. */
    public static function permission(Permission $permission): string
    {
        return self::name("permissions.{$permission->action()}") ?? Str::headline($permission->action());
    }

    public static function permissionGroup(string $group): string
    {
        return self::name("permission_groups.{$group}") ?? Str::headline($group);
    }

    /** A recorded event, e.g. `reservation.updated`. */
    public static function event(string $type): string
    {
        return self::name("events.{$type}") ?? Str::headline(str_replace('.', ' ', $type));
    }

    /** A record type of the activity log, by its slug (HistorySubjects). */
    public static function subject(string $slug): string
    {
        return self::name("subjects.{$slug}") ?? Str::headline($slug);
    }

    public static function field(string $field): string
    {
        return self::name("fields.{$field}") ?? Str::headline($field);
    }

    /** One of an enum's values. The statuses in words.php are named there. */
    public static function enum(BackedEnum $case): string
    {
        $key = Str::snake(class_basename($case)).'.'.$case->value;

        // The English words are the stored codes, so they are put in words too.
        return self::name("enums.{$key}")
            ?? Str::headline(Lang::has("words.{$key}", fallback: false) ? Words::status($case) : (string) $case->value);
    }

    /** Where a record came from, when the system wrote it; any other text as stored. */
    public static function channel(string $channel): string
    {
        return self::name("channels.{$channel}") ?? $channel;
    }

    /** A field of the reservation import, as on its mapping screen: "Arrival date". */
    public static function importField(string $field): string
    {
        return self::name("import_fields.{$field}") ?? $field;
    }

    /** A field of a rooms, activities or sales import, as on its matching screen (spec 055). */
    public static function importColumn(string $kind, string $field): string
    {
        return self::name("import_columns.{$kind}.{$field}") ?? Str::headline($field);
    }

    /** A known reason code; null for a reason a person typed, shown as typed. */
    public static function reason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        return self::name("reasons.{$reason}") ?? self::name("enums.knowledge_document_failure.{$reason}");
    }

    private static function name(string $key): ?string
    {
        $name = __("labels.{$key}");

        // The key itself when there is no such name, an array for a part of one.
        return is_string($name) && $name !== "labels.{$key}" ? $name : null;
    }
}
