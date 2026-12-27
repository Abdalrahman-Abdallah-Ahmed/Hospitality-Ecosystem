<?php

namespace App\Support\Housekeeping;

use App\Models\Hotel;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Locale;
use App\Support\Setup\PresetCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Gives a hotel its default Housekeeping and Maintenance teams and their
 * Cleaning, Inspection and Maintenance categories (SPEC-004, D7), and points
 * the hotel's settings at them.
 *
 * Only empty settings are filled: an admin's choice is never overwritten.
 * Idempotent, so it runs on every hotel creation and once for existing
 * hotels. Teams are unique by name per hotel, so an existing team of the
 * default name, in either language, is reused rather than duplicated — the only
 * lookup by name, made once here; everything afterwards reads the ids. A new
 * one is named in the hotel's default language (spec 053), as in the presets.
 */
class HotelOperationalDefaults
{
    public static function ensure(Hotel $hotel): void
    {
        // Defaults nobody chose, so not an entry in the hotel's activity log.
        EventLogger::withoutRecording(fn () => DB::transaction(function () use ($hotel): void {
            $changes = [];

            $housekeeping = self::team($hotel, $hotel->housekeeping_team_id, 'team.housekeeping', $changes, 'housekeeping_team_id');
            $maintenance = self::team($hotel, $hotel->maintenance_team_id, 'team.maintenance', $changes, 'maintenance_team_id');

            self::category($hotel, $housekeeping, $hotel->cleaning_task_category_id, 'task_category.housekeeping.cleaning', $changes, 'cleaning_task_category_id');
            self::category($hotel, $housekeeping, $hotel->inspection_task_category_id, 'task_category.housekeeping.inspection', $changes, 'inspection_task_category_id');
            self::category($hotel, $maintenance, $hotel->maintenance_task_category_id, 'task_category.maintenance.maintenance', $changes, 'maintenance_task_category_id');

            if ($changes !== []) {
                $hotel->forceFill($changes)->saveQuietly();
            }
        }));
    }

    /**
     * @param  string  $key  the team's item key in PresetCatalog
     * @param  array<string, string>  $changes
     */
    private static function team(Hotel $hotel, ?string $currentId, string $key, array &$changes, string $setting): Team
    {
        $current = $currentId ? Team::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->find($currentId) : null;

        if ($current) {
            return $current;
        }

        $names = PresetCatalog::names($key, Locale::forHotel($hotel));
        $team = Team::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->whereIn('name', $names)->first()
            ?? Team::withoutGlobalScope('hotel')->create(['hotel_id' => $hotel->id, 'name' => $names[0], 'is_active' => true]);

        $changes[$setting] = $team->id;

        return $team;
    }

    /**
     * @param  string  $key  the category's item key in PresetCatalog
     * @param  array<string, string>  $changes
     */
    private static function category(Hotel $hotel, Team $team, ?string $currentId, string $key, array &$changes, string $setting): void
    {
        if ($currentId && TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->whereKey($currentId)->exists()) {
            return;
        }

        $names = PresetCatalog::names($key, Locale::forHotel($hotel));
        $category = TaskCategory::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotel->id)
            ->where('team_id', $team->id)
            ->whereIn('name', $names)
            ->first()
            ?? TaskCategory::withoutGlobalScope('hotel')->create(['hotel_id' => $hotel->id, 'team_id' => $team->id, 'name' => $names[0]]);

        $changes[$setting] = $category->id;
    }
}
