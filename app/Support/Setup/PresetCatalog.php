<?php

namespace App\Support\Setup;

use App\Enums\Permission;
use App\Enums\PropertyPreset;
use App\Enums\RoomNumberingFormat;

/**
 * The setup presets (spec 033): what each one creates in a hotel.
 *
 * Product data, kept in code so it is versioned and tested with the rules
 * that read it (research R2). Every item has a stable key the client uses to
 * leave items out and to give room counts. The Housekeeping and Maintenance
 * teams and their Cleaning, Inspection and Maintenance categories carry the
 * names HotelOperationalDefaults gives every hotel, so a preset reuses them
 * instead of creating a second set (research R1).
 *
 * @phpstan-type RoomTypeItem array{key: string, name: string, description: string, adult_capacity: int, child_capacity: int, max_occupancy: int, beds: list<array{type: string, count: int}>, unit: string, prefix_code: string}
 * @phpstan-type CategoryItem array{key: string, name: string, description: string}
 * @phpstan-type TeamItem array{key: string, name: string, description: string, task_categories: list<CategoryItem>}
 * @phpstan-type StaffRoleItem array{key: string, name: string, description: string, permissions: list<Permission>}
 * @phpstan-type ActivityCategoryItem array{key: string, name: string, description: string}
 * @phpstan-type Preset array{key: PropertyPreset, numbering_suggestion: RoomNumberingFormat, room_types: list<RoomTypeItem>, teams: list<TeamItem>, staff_roles: list<StaffRoleItem>, activity_categories: list<ActivityCategoryItem>, settings: array<string, string>}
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
     * @return list<Preset>
     */
    public static function all(): array
    {
        return array_map(self::get(...), PropertyPreset::cases());
    }

    /**
     * @return Preset
     */
    public static function get(PropertyPreset $preset): array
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
     * @return Preset
     */
    private static function smallHotel(): array
    {
        return [
            'key' => PropertyPreset::SMALL_HOTEL,
            'numbering_suggestion' => RoomNumberingFormat::SEQUENCE,
            'room_types' => [
                self::roomType('single', 'Single', 'A room for one guest.', 1, 0, 1, [['single', 1]], 'SGL'),
                self::roomType('double', 'Double', 'A room for two with a double bed.', 2, 0, 2, [['double', 1]], 'DBL'),
                self::roomType('twin', 'Twin', 'A room for two with two single beds.', 2, 0, 2, [['single', 2]], 'TWN'),
                self::roomType('family', 'Family', 'A room for two adults and two children.', 2, 2, 4, [['double', 1], ['single', 2]], 'FAM'),
            ],
            'teams' => [
                self::housekeeping([]),
                self::maintenance([]),
                self::team('front_desk', 'Front Desk', 'Reception and guest requests.', [
                    self::category('front_desk', 'guest_request', 'Guest request', 'Something a guest asked for.'),
                ]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole()],
            'activity_categories' => [
                self::activityCategory('dining', 'Dining', 'Breakfast, meals and drinks.'),
                self::activityCategory('local_tours', 'Local tours', 'Trips and tours nearby.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return Preset
     */
    private static function cityHotel(): array
    {
        return [
            'key' => PropertyPreset::CITY_HOTEL,
            'numbering_suggestion' => RoomNumberingFormat::BY_FLOOR,
            'room_types' => [
                self::roomType('standard_single', 'Standard Single', 'A standard room for one guest.', 1, 0, 1, [['single', 1]], 'SSG'),
                self::roomType('standard_double', 'Standard Double', 'A standard room for two with a queen bed.', 2, 0, 2, [['queen', 1]], 'SDB'),
                self::roomType('twin', 'Twin', 'A room for two with two single beds.', 2, 0, 2, [['single', 2]], 'TWN'),
                self::roomType('deluxe', 'Deluxe', 'A larger room for two with a king bed.', 2, 0, 2, [['king', 1]], 'DLX'),
                self::roomType('junior_suite', 'Junior Suite', 'A suite for two adults and one child.', 2, 1, 3, [['king', 1], ['sofa_bed', 1]], 'JST'),
            ],
            'teams' => [
                self::frontOffice(),
                self::housekeeping([self::category('housekeeping', 'laundry', 'Laundry', 'Guest and hotel laundry.')]),
                self::maintenance([self::category('maintenance', 'preventive_maintenance', 'Preventive maintenance', 'Planned checks and servicing.')]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::supervisorRole()],
            'activity_categories' => [
                self::activityCategory('dining', 'Dining', 'Breakfast, meals and drinks.'),
                self::activityCategory('airport_transfer', 'Airport transfer', 'Rides to and from the airport.'),
                self::activityCategory('city_tours', 'City tours', 'Guided tours of the city.'),
                self::activityCategory('meeting_rooms', 'Meeting rooms', 'Rooms for meetings and events.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return Preset
     */
    private static function resort(): array
    {
        return [
            'key' => PropertyPreset::RESORT,
            'numbering_suggestion' => RoomNumberingFormat::BUILDING_BLOCK,
            'room_types' => [
                self::roomType('deluxe_room', 'Deluxe Room', 'A room for two adults and one child with a king bed.', 2, 1, 3, [['king', 1]], 'DLX'),
                self::roomType('family_room', 'Family Room', 'A room for two adults and two children.', 2, 2, 4, [['king', 1], ['single', 2]], 'FAM'),
                self::roomType('junior_suite', 'Junior Suite', 'A suite for two adults and one child.', 2, 1, 3, [['king', 1], ['sofa_bed', 1]], 'JST'),
                self::roomType('suite', 'Suite', 'A suite for up to four guests.', 2, 2, 4, [['king', 1], ['sofa_bed', 1]], 'STE'),
                self::roomType('villa', 'Villa', 'A villa for up to six guests.', 4, 2, 6, [['king', 2], ['single', 2]], 'VIL'),
            ],
            'teams' => [
                self::frontOffice(),
                self::housekeeping([
                    self::category('housekeeping', 'turndown', 'Turndown', 'Evening turndown service.'),
                    self::category('housekeeping', 'laundry', 'Laundry', 'Guest and hotel laundry.'),
                ]),
                self::maintenance([
                    self::category('maintenance', 'preventive_maintenance', 'Preventive maintenance', 'Planned checks and servicing.'),
                    self::category('maintenance', 'pool_and_grounds', 'Pool & grounds', 'Pools, gardens and outdoor areas.'),
                ]),
                self::guestExperience(),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::supervisorRole(), self::guestExperienceRole()],
            'activity_categories' => [
                self::activityCategory('spa_and_wellness', 'Spa & wellness', 'Treatments, massages and wellness.'),
                self::activityCategory('water_sports', 'Water sports', 'Diving, snorkelling and boats.'),
                self::activityCategory('excursions', 'Excursions', 'Trips off site.'),
                self::activityCategory('kids_club', 'Kids club', 'Activities for children.'),
                self::activityCategory('dining', 'Dining', 'Restaurants, meals and drinks.'),
                self::activityCategory('fitness', 'Fitness', 'Gym and classes.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * Dorm beds are rooms of one guest each, so a bed is booked on its own
     * (spec clarification). `unit` tells the client to call them beds.
     *
     * @return Preset
     */
    private static function hostel(): array
    {
        return [
            'key' => PropertyPreset::HOSTEL,
            'numbering_suggestion' => RoomNumberingFormat::TYPE_PREFIX,
            'room_types' => [
                self::roomType('dorm_mixed', 'Dorm bed – mixed', 'One bed in a shared mixed dorm.', 1, 0, 1, [['bunk', 1]], 'DMX', 'bed'),
                self::roomType('dorm_female', 'Dorm bed – female only', 'One bed in a shared female-only dorm.', 1, 0, 1, [['bunk', 1]], 'DFM', 'bed'),
                self::roomType('private_double', 'Private Double', 'A private room for two with a double bed.', 2, 0, 2, [['double', 1]], 'PDB'),
                self::roomType('private_twin', 'Private Twin', 'A private room for two with two single beds.', 2, 0, 2, [['single', 2]], 'PTW'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'bed_change', 'Bed change', 'Changing a dorm bed between guests.')]),
                self::maintenance([]),
                self::team('front_desk', 'Front Desk', 'Reception and guest requests.', [
                    self::category('front_desk', 'guest_request', 'Guest request', 'Something a guest asked for.'),
                ]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole()],
            'activity_categories' => [
                self::activityCategory('walking_tours', 'Walking tours', 'Guided walks around town.'),
                self::activityCategory('social_events', 'Social events', 'Get-togethers for guests.'),
                self::activityCategory('pub_crawls', 'Pub crawls', 'Evenings out with other guests.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return Preset
     */
    private static function servicedApartments(): array
    {
        return [
            'key' => PropertyPreset::SERVICED_APARTMENTS,
            'numbering_suggestion' => RoomNumberingFormat::BY_FLOOR,
            'room_types' => [
                self::roomType('studio', 'Studio', 'A studio for two with a queen bed.', 2, 0, 2, [['queen', 1]], 'STU'),
                self::roomType('one_bedroom', 'One-bedroom apartment', 'One bedroom for two adults and one child.', 2, 1, 3, [['queen', 1], ['sofa_bed', 1]], 'ONE'),
                self::roomType('two_bedroom', 'Two-bedroom apartment', 'Two bedrooms for four adults and two children.', 4, 2, 6, [['queen', 2], ['sofa_bed', 1]], 'TWO'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'linen_change', 'Linen change', 'Fresh linen and towels.')]),
                self::maintenance([self::category('maintenance', 'appliance_check', 'Appliance check', 'Kitchen and appliance checks.')]),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole()],
            'activity_categories' => [
                self::activityCategory('airport_transfer', 'Airport transfer', 'Rides to and from the airport.'),
                self::activityCategory('grocery_delivery', 'Grocery delivery', 'Groceries brought to the apartment.'),
                self::activityCategory('local_tours', 'Local tours', 'Trips and tours nearby.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * A beach or desert camp, like those along the Nuweiba coast: simple huts
     * with shared bathrooms, a few chalets with their own, and a large Bedouin
     * tent for groups. Huts are spread out, so they are numbered in one run.
     *
     * @return Preset
     */
    private static function camp(): array
    {
        return [
            'key' => PropertyPreset::CAMP,
            'numbering_suggestion' => RoomNumberingFormat::SEQUENCE,
            'room_types' => [
                self::roomType('beach_hut', 'Beach hut', 'A simple hut for two on the beach, with shared bathrooms.', 2, 0, 2, [['mattress', 2]], 'HUT'),
                self::roomType('family_hut', 'Family hut', 'A hut for two adults and two children, with shared bathrooms.', 2, 2, 4, [['mattress', 4]], 'FHT'),
                self::roomType('chalet', 'Chalet', 'A chalet for two adults and one child with its own bathroom.', 2, 1, 3, [['double', 1], ['mattress', 1]], 'CHL'),
                self::roomType('bedouin_tent', 'Bedouin tent', 'A large tent for a group of up to six.', 6, 0, 6, [['mattress', 6]], 'TNT'),
            ],
            'teams' => [
                self::housekeeping([self::category('housekeeping', 'shared_bathrooms', 'Shared bathrooms', 'Cleaning the shared bathrooms and showers.')]),
                self::maintenance([
                    self::category('maintenance', 'beach_and_grounds', 'Beach & grounds', 'The beach, shades and outdoor areas.'),
                    self::category('maintenance', 'power_and_water', 'Power & water', 'Generator, solar panels and water tanks.'),
                ]),
                self::team('front_desk', 'Front Desk', 'Reception and guest requests.', [
                    self::category('front_desk', 'guest_request', 'Guest request', 'Something a guest asked for.'),
                ]),
                self::guestExperience(),
            ],
            'staff_roles' => [self::frontDeskRole(), self::housekeeperRole(), self::maintenanceRole(), self::guestExperienceRole()],
            'activity_categories' => [
                self::activityCategory('dining', 'Dining', 'The camp restaurant, meals and drinks.'),
                self::activityCategory('snorkelling_and_diving', 'Snorkelling & diving', 'Reef trips, gear and dive centres.'),
                self::activityCategory('desert_safaris', 'Desert safaris', 'Jeep and camel trips into the desert and canyons.'),
                self::activityCategory('bedouin_evenings', 'Bedouin evenings', 'Bonfires, Bedouin dinners and stargazing.'),
            ],
            'settings' => self::defaultSettings(),
        ];
    }

    /**
     * @return TeamItem
     */
    private static function guestExperience(): array
    {
        return self::team('guest_experience', 'Guest Experience', 'Activities, excursions and guest events.', [
            self::category('guest_experience', 'activity_setup', 'Activity setup', 'Getting an activity ready.'),
            self::category('guest_experience', 'excursion', 'Excursion', 'Running a trip off site.'),
        ]);
    }

    /**
     * The default Housekeeping team (HotelOperationalDefaults) with its
     * Cleaning and Inspection categories, plus the preset's extras.
     *
     * @param  list<CategoryItem>  $extra
     * @return TeamItem
     */
    private static function housekeeping(array $extra): array
    {
        return self::team('housekeeping', 'Housekeeping', 'Cleaning and inspecting rooms.', [
            self::category('housekeeping', 'cleaning', 'Cleaning', 'Cleaning a room.'),
            self::category('housekeeping', 'inspection', 'Inspection', 'Checking a cleaned room.'),
            ...$extra,
        ]);
    }

    /**
     * The default Maintenance team with its Maintenance category, plus extras.
     *
     * @param  list<CategoryItem>  $extra
     * @return TeamItem
     */
    private static function maintenance(array $extra): array
    {
        return self::team('maintenance', 'Maintenance', 'Repairs and upkeep.', [
            self::category('maintenance', 'maintenance', 'Maintenance', 'Fixing something that is broken.'),
            ...$extra,
        ]);
    }

    /**
     * @return TeamItem
     */
    private static function frontOffice(): array
    {
        return self::team('front_office', 'Front Office', 'Reception, concierge and guest requests.', [
            self::category('front_office', 'guest_request', 'Guest request', 'Something a guest asked for.'),
            self::category('front_office', 'concierge', 'Concierge', 'Bookings and help for guests.'),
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
     * @return StaffRoleItem
     */
    private static function frontDeskRole(): array
    {
        return self::staffRole('front_desk', 'Front Desk', 'Reservations, check-in and check-out, and guests.', self::frontDeskPermissions());
    }

    /**
     * @return StaffRoleItem
     */
    private static function housekeeperRole(): array
    {
        return self::staffRole('housekeeper', 'Housekeeper', 'Cleaning rooms and updating their status.', [
            Permission::ROOMS_VIEW,
            Permission::ROOMS_UPDATE_HOUSEKEEPING_STATUS,
            Permission::TASKS_VIEW,
            Permission::TASKS_UPDATE,
        ]);
    }

    /**
     * @return StaffRoleItem
     */
    private static function maintenanceRole(): array
    {
        return self::staffRole('maintenance_technician', 'Maintenance Technician', 'Repairs, and taking rooms out of order.', [
            Permission::ROOMS_VIEW,
            Permission::ROOMS_SET_OUT_OF_ORDER,
            Permission::TASKS_VIEW,
            Permission::TASKS_UPDATE,
        ]);
    }

    /**
     * @return StaffRoleItem
     */
    private static function supervisorRole(): array
    {
        return self::staffRole('supervisor', 'Supervisor', 'Front desk work plus running tasks and teams.', [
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
            Permission::TRANSACTIONS_VIEW,
            Permission::HISTORY_VIEW,
        ]);
    }

    /**
     * Approving and generating recommendations stay with admins
     * (constitution rule 17), so this role only views and follows them up.
     *
     * @return StaffRoleItem
     */
    private static function guestExperienceRole(): array
    {
        return self::staffRole('guest_experience', 'Guest Experience', 'Activities, bookings and recommendations.', [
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
     * @return RoomTypeItem
     */
    private static function roomType(string $slug, string $name, string $description, int $adults, int $children, int $max, array $beds, string $prefixCode, string $unit = 'room'): array
    {
        return [
            'key' => "room_type.{$slug}",
            'name' => $name,
            'description' => $description,
            'adult_capacity' => $adults,
            'child_capacity' => $children,
            'max_occupancy' => $max,
            'beds' => array_map(fn (array $bed) => ['type' => $bed[0], 'count' => $bed[1]], $beds),
            'unit' => $unit,
            'prefix_code' => $prefixCode,
        ];
    }

    /**
     * @param  list<CategoryItem>  $categories
     * @return TeamItem
     */
    private static function team(string $slug, string $name, string $description, array $categories): array
    {
        return ['key' => "team.{$slug}", 'name' => $name, 'description' => $description, 'task_categories' => $categories];
    }

    /**
     * @return CategoryItem
     */
    private static function category(string $team, string $slug, string $name, string $description): array
    {
        return ['key' => "task_category.{$team}.{$slug}", 'name' => $name, 'description' => $description];
    }

    /**
     * @param  list<Permission>  $permissions
     * @return StaffRoleItem
     */
    private static function staffRole(string $slug, string $name, string $description, array $permissions): array
    {
        return ['key' => "staff_role.{$slug}", 'name' => $name, 'description' => $description, 'permissions' => array_values(array_unique($permissions, SORT_REGULAR))];
    }

    /**
     * @return ActivityCategoryItem
     */
    private static function activityCategory(string $slug, string $name, string $description): array
    {
        return ['key' => "activity_category.{$slug}", 'name' => $name, 'description' => $description];
    }
}
