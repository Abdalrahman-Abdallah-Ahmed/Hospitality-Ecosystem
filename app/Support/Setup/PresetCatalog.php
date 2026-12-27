<?php

namespace App\Support\Setup;

use App\Enums\Permission;
use App\Enums\PropertyPreset;
use App\Enums\RoomNumberingFormat;
use App\Support\Localization\Locale;
use Illuminate\Support\Facades\Lang;

/**
 * The setup presets (spec 033): what each one creates in a hotel.
 *
 * Product data, kept in code so it is versioned and tested with the rules
 * that read it (research R2). Every item has a stable key the client uses to
 * leave items out and to give room counts, and its name and description are in
 * lang/{en,ar}/setup.php under that key (spec 053). HotelOperationalDefaults
 * gives every hotel the Housekeeping and Maintenance teams and their Cleaning,
 * Inspection and Maintenance categories from the same keys, so a preset reuses
 * them instead of creating a second set (research R1).
 *
 * @phpstan-type RoomTypeItem array{key: string, name: string, description: string, adult_capacity: int, child_capacity: int, max_occupancy: int, beds: list<array{type: string, count: int}>, unit: string, prefix_code: string}
 * @phpstan-type NamedItem array{key: string, name: string, description: string}
 * @phpstan-type TeamItem array{key: string, name: string, description: string, task_categories: list<NamedItem>}
 * @phpstan-type StaffRoleItem array{key: string, name: string, description: string, permissions: list<Permission>}
 * @phpstan-type Preset array{key: PropertyPreset, numbering_suggestion: RoomNumberingFormat, room_types: list<RoomTypeItem>, teams: list<TeamItem>, staff_roles: list<StaffRoleItem>, activity_categories: list<NamedItem>, settings: array<string, string>}
 */
class PresetCatalog
{
    /**
     * The hotel setting columns a preset may fill, in the order they are
     * filled. Teams before the categories that belong to them.
     */
    public const SETTINGS = [
        'housekeeping_team_id',
        'cleaning_task_category_id',
        'inspection_task_category_id',
        'maintenance_team_id',
        'maintenance_task_category_id',
    ];

    /**
     * @param  string  $locale  the hotel's default language: what is created is named in it
     * @return list<Preset>
     */
    public static function all(string $locale = Locale::DEFAULT): array
    {
        return array_map(fn (PropertyPreset $preset) => self::get($preset, $locale), PropertyPreset::cases());
    }

    /**
     * @param  string  $locale  the hotel's default language: what is created is named in it
     * @return Preset
     */
    public static function get(PropertyPreset $preset, string $locale = Locale::DEFAULT): array
    {
        $items = self::items($preset);

        foreach (['room_types', 'teams', 'staff_roles', 'activity_categories'] as $kind) {
            $items[$kind] = array_map(fn (array $item) => self::named($item, $preset, $locale), $items[$kind]);
        }

        return $items;
    }

    /** An item's name in one language. */
    public static function name(string $key, string $locale): string
    {
        return __("setup.{$key}.name", locale: $locale);
    }

    /**
     * Every name an item can already have in a hotel, whose language may have
     * changed since (research R7), the given language's first.
     *
     * @return list<string>
     */
    public static function names(string $key, string $locale): array
    {
        return array_map(
            fn (string $language) => self::name($key, $language),
            array_values(array_unique([$locale, ...Locale::SUPPORTED])),
        );
    }

    /**
     * An item with its name and description, and a team's categories with theirs.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function named(array $item, PropertyPreset $preset, string $locale): array
    {
        // A preset may describe a shared item in its own words.
        $own = "setup.{$item['key']}.description_{$preset->value}";
        $description = Lang::has($own, $locale) ? $own : "setup.{$item['key']}.description";

        if (isset($item['task_categories'])) {
            $item['task_categories'] = array_map(fn (array $category) => self::named($category, $preset, $locale), $item['task_categories']);
        }

        return [
            'key' => $item['key'],
            'name' => self::name($item['key'], $locale),
            'description' => __($description, locale: $locale),
            ...$item,
        ];
    }

    /**
     * What a preset holds, before its texts are added.
     *
     * @return array<string, mixed>
     */
    private static function items(PropertyPreset $preset): array
    {
        return match ($preset) {
            PropertyPreset::SMALL_HOTEL => self::smallHotel(),
            PropertyPreset::CITY_HOTEL => self::cityHotel(),
            PropertyPreset::RESORT => self::resort(),
            PropertyPreset::HOSTEL => self::hostel(),
            PropertyPreset::SERVICED_APARTMENTS => self::servicedApartments(),
            PropertyPreset::CAMP => self::camp(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function smallHotel(): array
    {
        return [
            'key' => PropertyPreset::SMALL_HOTEL,
            'numbering_suggestion' => RoomNumberingFormat::SEQUENCE,
            'room_types' => [
                self::roomType('single', 1, 0, 1, [['single', 1]], 'SGL'),
                self::roomType('double', 2, 0, 2, [['double', 1]], 'DBL'),
                self::roomType('twin', 2, 0, 2, [['single', 2]], 'TWN'),
                self::roomType('family', 2, 2, 4, [['double', 1], ['single', 2]], 'FAM'),
            ],
            'teams' => [
                self::housekeeping([]),
                self::maintenance([]),
                self::team('front_desk', [
                    self::category('front_desk', 'guest_request'),
                ]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole()],
            'activity_categories' => [
                self::activityCategory('dining'),
                self::activityCategory('local_tours'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cityHotel(): array
    {
        return [
            'key' => PropertyPreset::CITY_HOTEL,
            'numbering_suggestion' => RoomNumberingFormat::BY_FLOOR,
            'room_types' => [
                self::roomType('standard_single', 1, 0, 1, [['single', 1]], 'SSG'),
                self::roomType('standard_double', 2, 0, 2, [['queen', 1]], 'SDB'),
                self::roomType('twin', 2, 0, 2, [['single', 2]], 'TWN'),
                self::roomType('deluxe', 2, 0, 2, [['king', 1]], 'DLX'),
                self::roomType('junior_suite', 2, 1, 3, [['king', 1], ['sofa_bed', 1]], 'JST'),
            ],
            'teams' => [
                self::frontOffice(),
                self::housekeeping([self::category('housekeeping', 'laundry')]),
                self::maintenance([self::category('maintenance', 'preventive_maintenance')]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::supervisorRole()],
            'activity_categories' => [
                self::activityCategory('dining'),
                self::activityCategory('airport_transfer'),
                self::activityCategory('city_tours'),
                self::activityCategory('meeting_rooms'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function resort(): array
    {
        return [
            'key' => PropertyPreset::RESORT,
            'numbering_suggestion' => RoomNumberingFormat::BUILDING_BLOCK,
            'room_types' => [
                self::roomType('deluxe_room', 2, 1, 3, [['king', 1]], 'DLX'),
                self::roomType('family_room', 2, 2, 4, [['king', 1], ['single', 2]], 'FAM'),
                self::roomType('junior_suite', 2, 1, 3, [['king', 1], ['sofa_bed', 1]], 'JST'),
                self::roomType('suite', 2, 2, 4, [['king', 1], ['sofa_bed', 1]], 'STE'),
                self::roomType('villa', 4, 2, 6, [['king', 2], ['single', 2]], 'VIL'),
            ],
            'teams' => [
                self::frontOffice(),
                self::housekeeping([
                    self::category('housekeeping', 'turndown'),
                    self::category('housekeeping', 'laundry'),
                ]),
                self::maintenance([
                    self::category('maintenance', 'preventive_maintenance'),
                    self::category('maintenance', 'pool_and_grounds'),
                ]),
                self::guestExperience(),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::supervisorRole(), self::guestExperienceRole()],
            'activity_categories' => [
                self::activityCategory('spa_and_wellness'),
                self::activityCategory('water_sports'),
                self::activityCategory('excursions'),
                self::activityCategory('kids_club'),
                self::activityCategory('dining'),
                self::activityCategory('fitness'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * Dorm beds are rooms of one guest each, so a bed is booked on its own
     * (spec clarification). `unit` tells the client to call them beds.
     *
     * @return array<string, mixed>
     */
    private static function hostel(): array
    {
        return [
            'key' => PropertyPreset::HOSTEL,
            'numbering_suggestion' => RoomNumberingFormat::TYPE_PREFIX,
            'room_types' => [
                self::roomType('dorm_mixed', 1, 0, 1, [['bunk', 1]], 'DMX', 'bed'),
                self::roomType('dorm_female', 1, 0, 1, [['bunk', 1]], 'DFM', 'bed'),
                self::roomType('private_double', 2, 0, 2, [['double', 1]], 'PDB'),
                self::roomType('private_twin', 2, 0, 2, [['single', 2]], 'PTW'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'bed_change')]),
                self::maintenance([]),
                self::team('front_desk', [
                    self::category('front_desk', 'guest_request'),
                ]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole()],
            'activity_categories' => [
                self::activityCategory('walking_tours'),
                self::activityCategory('social_events'),
                self::activityCategory('pub_crawls'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function servicedApartments(): array
    {
        return [
            'key' => PropertyPreset::SERVICED_APARTMENTS,
            'numbering_suggestion' => RoomNumberingFormat::BY_FLOOR,
            'room_types' => [
                self::roomType('studio', 2, 0, 2, [['queen', 1]], 'STU'),
                self::roomType('one_bedroom', 2, 1, 3, [['queen', 1], ['sofa_bed', 1]], 'ONE'),
                self::roomType('two_bedroom', 4, 2, 6, [['queen', 2], ['sofa_bed', 1]], 'TWO'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'linen_change')]),
                self::maintenance([self::category('maintenance', 'appliance_check')]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole()],
            'activity_categories' => [
                self::activityCategory('airport_transfer'),
                self::activityCategory('grocery_delivery'),
                self::activityCategory('local_tours'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * A beach or desert camp, like those along the Nuweiba coast: simple huts
     * with shared bathrooms, a few chalets with their own, and a large Bedouin
     * tent for groups. Huts are spread out, so they are numbered in one run.
     *
     * @return array<string, mixed>
     */
    private static function camp(): array
    {
        return [
            'key' => PropertyPreset::CAMP,
            'numbering_suggestion' => RoomNumberingFormat::SEQUENCE,
            'room_types' => [
                self::roomType('beach_hut', 2, 0, 2, [['mattress', 2]], 'HUT'),
                self::roomType('family_hut', 2, 2, 4, [['mattress', 4]], 'FHT'),
                self::roomType('chalet', 2, 1, 3, [['double', 1], ['mattress', 1]], 'CHL'),
                self::roomType('bedouin_tent', 6, 0, 6, [['mattress', 6]], 'TNT'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'shared_bathrooms')]),
                self::maintenance([
                    self::category('maintenance', 'beach_and_grounds'),
                    self::category('maintenance', 'power_and_water'),
                ]),
                self::team('front_desk', [
                    self::category('front_desk', 'guest_request'),
                ]),
                self::guestExperience(),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::guestExperienceRole()],
            'activity_categories' => [
                self::activityCategory('dining'),
                self::activityCategory('snorkelling_and_diving'),
                self::activityCategory('desert_safaris'),
                self::activityCategory('bedouin_evenings'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function guestExperience(): array
    {
        return self::team('guest_experience', [
            self::category('guest_experience', 'activity_setup'),
            self::category('guest_experience', 'excursion'),
        ]);
    }

    /**
     * The default Housekeeping team (HotelOperationalDefaults) with its
     * Cleaning and Inspection categories, plus the preset's extras.
     *
     * @param  list<array<string, mixed>>  $extra
     * @return array<string, mixed>
     */
    private static function housekeeping(array $extra): array
    {
        return self::team('housekeeping', [
            self::category('housekeeping', 'cleaning'),
            self::category('housekeeping', 'inspection'),
            ...$extra,
        ]);
    }

    /**
     * The default Maintenance team with its Maintenance category, plus extras.
     *
     * @param  list<array<string, mixed>>  $extra
     * @return array<string, mixed>
     */
    private static function maintenance(array $extra): array
    {
        return self::team('maintenance', [
            self::category('maintenance', 'maintenance'),
            ...$extra,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function frontOffice(): array
    {
        return self::team('front_office', [
            self::category('front_office', 'guest_request'),
            self::category('front_office', 'concierge'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function defaultSettings(): array
    {
        return [
            'housekeeping_team_id' => 'team.housekeeping',
            'cleaning_task_category_id' => 'task_category.housekeeping.cleaning',
            'inspection_task_category_id' => 'task_category.housekeeping.inspection',
            'maintenance_team_id' => 'team.maintenance',
            'maintenance_task_category_id' => 'task_category.maintenance.maintenance',
        ];
    }

    /**
     * @return list<Permission>
     */
    private static function frontDeskPermissions(): array
    {
        return [
            Permission::RESERVATIONS_VIEW,
            Permission::RESERVATIONS_CREATE,
            Permission::RESERVATIONS_UPDATE,
            Permission::RESERVATIONS_ASSIGN_ROOM,
            Permission::RESERVATIONS_MOVE_ROOM,
            Permission::RESERVATIONS_NO_SHOW,
            Permission::RESERVATIONS_VOUCHER,
            Permission::RESERVATIONS_VOUCHER_EMAIL,
            Permission::AVAILABILITY_VIEW,
            Permission::STAYS_VIEW,
            Permission::STAYS_CHECK_IN,
            Permission::STAYS_CHECK_OUT,
            Permission::GUESTS_VIEW,
            Permission::GUESTS_CREATE,
            Permission::GUESTS_UPDATE,
            Permission::BOOKINGS_VIEW,
            Permission::BOOKINGS_CREATE,
            Permission::ROOMS_VIEW,
            Permission::ACTIVITIES_VIEW,
            Permission::CONVERSATIONS_VIEW,
            Permission::DASHBOARD_VIEW,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function frontDeskRole(): array
    {
        return self::staffRole('front_desk', self::frontDeskPermissions());
    }

    /**
     * @return array<string, mixed>
     */
    private static function housekeeperRole(): array
    {
        return self::staffRole('housekeeper', [
            Permission::ROOMS_VIEW,
            Permission::ROOMS_UPDATE_HOUSEKEEPING_STATUS,
            Permission::TASKS_VIEW,
            Permission::TASKS_UPDATE,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function maintenanceRole(): array
    {
        return self::staffRole('maintenance_technician', [
            Permission::ROOMS_VIEW,
            Permission::ROOMS_SET_OUT_OF_ORDER,
            Permission::TASKS_VIEW,
            Permission::TASKS_UPDATE,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function supervisorRole(): array
    {
        return self::staffRole('supervisor', [
            ...self::frontDeskPermissions(),
            Permission::TASKS_VIEW,
            Permission::TASKS_CREATE,
            Permission::TASKS_UPDATE,
            Permission::TASKS_DELETE,
            Permission::TEAMS_VIEW,
            Permission::TEAMS_CREATE,
            Permission::TEAMS_UPDATE,
            Permission::TEAMS_DELETE,
            Permission::TASK_CATEGORIES_VIEW,
            Permission::TASK_CATEGORIES_CREATE,
            Permission::TASK_CATEGORIES_UPDATE,
            Permission::TASK_CATEGORIES_DELETE,
            Permission::SALES_VIEW,
            Permission::HISTORY_VIEW,
        ]);
    }

    /**
     * Approving and generating recommendations stay with admins
     * (constitution rule 17), so this role only views and follows them up.
     *
     * @return array<string, mixed>
     */
    private static function guestExperienceRole(): array
    {
        return self::staffRole('guest_experience', [
            Permission::GUESTS_VIEW,
            Permission::CONVERSATIONS_VIEW,
            Permission::ACTIVITIES_VIEW,
            Permission::ACTIVITIES_CREATE,
            Permission::ACTIVITIES_UPDATE,
            Permission::ACTIVITIES_DELETE,
            Permission::ACTIVITY_CATEGORIES_VIEW,
            Permission::BOOKINGS_VIEW,
            Permission::BOOKINGS_CREATE,
            Permission::BOOKINGS_UPDATE,
            Permission::BOOKINGS_UPDATE_STATUS,
            Permission::RECOMMENDATIONS_VIEW,
            Permission::RECOMMENDATIONS_UPDATE,
            Permission::RECOMMENDATIONS_RECORD_OUTCOME,
        ]);
    }

    /**
     * @param  list<array{0: string, 1: int}>  $beds
     * @return array<string, mixed>
     */
    private static function roomType(string $slug, int $adults, int $children, int $max, array $beds, string $prefixCode, string $unit = 'room'): array
    {
        return [
            'key' => "room_type.{$slug}",
            'adult_capacity' => $adults,
            'child_capacity' => $children,
            'max_occupancy' => $max,
            'beds' => array_map(fn (array $bed) => ['type' => $bed[0], 'count' => $bed[1]], $beds),
            'unit' => $unit,
            'prefix_code' => $prefixCode,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $categories
     * @return array<string, mixed>
     */
    private static function team(string $slug, array $categories): array
    {
        return ['key' => "team.{$slug}", 'task_categories' => $categories];
    }

    /**
     * @return array<string, mixed>
     */
    private static function category(string $team, string $slug): array
    {
        return ['key' => "task_category.{$team}.{$slug}"];
    }

    /**
     * @param  list<Permission>  $permissions
     * @return array<string, mixed>
     */
    private static function staffRole(string $slug, array $permissions): array
    {
        return ['key' => "staff_role.{$slug}", 'permissions' => array_values(array_unique($permissions, SORT_REGULAR))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function activityCategory(string $slug): array
    {
        return ['key' => "activity_category.{$slug}"];
    }
}
