<?php

namespace App\Services;

use App\Enums\HotelSetupStatus;
use App\Enums\HousekeepingStatusesEnum;
use App\Enums\PropertyPreset;
use App\Enums\PropertyType;
use App\Enums\RoomNumberingFormat;
use App\Enums\RoomStatusesEnum;
use App\Http\Requests\Setup\RoomPreviewRequest;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\HotelSetup;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\StaffRole;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\PlanLimits;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Locale;
use App\Support\Setup\PresetCatalog;
use App\Support\Setup\RoomNumberPlanner;
use App\Support\Setup\SetupConflict;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The hotel setup wizard (spec 033): what a preset would create in a hotel,
 * applying it, undoing it while nothing depends on it, and dismissing the
 * reminder.
 *
 * Every write runs in one transaction under the hotel row's lock, so two
 * applies at once cannot both succeed (research R7). The per-record audit
 * events are paused for the bulk writes and one summary event is written
 * instead (research R9).
 */
class HotelSetupService
{
    /** The kinds of record a preset writes, in creation order. */
    private const KINDS = ['team', 'task_category', 'room_type', 'staff_role', 'activity_category', 'room'];

    /** Rooms are inserted in batches this size. */
    private const ROOM_BATCH = 500;

    public function __construct(private readonly RoomNumberPlanner $planner) {}

    /**
     * The setup row of a hotel, if it has one.
     */
    public function setupOf(Hotel $hotel): ?HotelSetup
    {
        return HotelSetup::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first();
    }

    /**
     * The catalog endpoint's body: the questions, the presets with what
     * already exists in this hotel, the numbering formats and the limits.
     *
     * @return array<string, mixed>
     */
    public function catalogFor(Hotel $hotel): array
    {
        $presets = [];

        foreach (PresetCatalog::all(Locale::forHotel($hotel)) as $preset) {
            $existing = $this->existing($hotel, $preset);
            $mark = fn (array $item) => [...$item, 'exists' => isset($existing[$item['key']])];

            $teams = array_map(fn (array $team) => [
                ...$mark($team),
                'task_categories' => array_map($mark, $team['task_categories']),
            ], $preset['teams']);

            $presets[] = [
                'key' => $preset['key']->value,
                'numbering_suggestion' => $preset['numbering_suggestion']->value,
                'summary' => $this->counts($this->toCreate($preset, [], $existing)),
                'room_types' => array_map($mark, $preset['room_types']),
                'teams' => $teams,
                'staff_roles' => array_map(fn (array $role) => [
                    ...$mark($role),
                    'permissions' => array_map(fn ($p) => $p->value, $role['permissions']),
                ], $preset['staff_roles']),
                'activity_categories' => array_map($mark, $preset['activity_categories']),
                'settings' => $preset['settings'],
            ];
        }

        return [
            'questions' => [
                ['key' => 'property_type', 'multiple' => false, 'required' => true, 'default' => null,
                    'options' => array_column(PropertyType::cases(), 'value')],
                ['key' => 'size', 'multiple' => false, 'required' => true, 'default' => 'from_21_to_80',
                    'when' => ['property_type' => 'hotel'], 'options' => ['up_to_20', 'from_21_to_80', 'over_80']],
                ['key' => 'facilities', 'multiple' => true, 'required' => false, 'default' => [],
                    'when' => ['property_type' => 'hotel'], 'options' => ['spa', 'pool_or_beach', 'tours', 'kids_club']],
            ],
            'presets' => $presets,
            'numbering_formats' => array_map(
                fn (string $key, array $settings) => ['key' => $key, 'settings' => (object) $settings],
                array_keys(RoomNumberPlanner::formats()),
                RoomNumberPlanner::formats(),
            ),
            'limits' => [
                'rooms_per_type' => RoomPreviewRequest::ROOMS_PER_TYPE,
                'rooms_total' => RoomPreviewRequest::ROOMS_TOTAL,
                'max_price' => RoomPreviewRequest::MAX_PRICE,
            ],
        ];
    }

    /**
     * The room numbers a plan would get, without writing anything (FR-025).
     *
     * @param  list<string>  $exclude
     * @param  list<array{key: string, count: int, price?: float|int|null}>  $rooms
     * @param  array{format?: string|null, settings?: array<string, mixed>|null}  $numbering
     * @return array{total: int, types: list<array{key: string, count: int, first: string|null, last: string|null}>, skipped_numbers: list<string>}
     */
    public function previewRooms(Hotel $hotel, PropertyPreset $presetKey, array $exclude, array $rooms, array $numbering): array
    {
        $preset = PresetCatalog::get($presetKey, Locale::forHotel($hotel));
        $existing = $this->existing($hotel, $preset);
        $this->assertRoomsKept($preset, $exclude, $existing, $rooms);

        $plan = $this->planRooms($hotel, $preset, $rooms, $numbering);
        $types = [];

        foreach ($this->ordered($preset, $rooms) as $line) {
            if ($line['count'] === 0) {
                continue;
            }

            $numbers = array_column(array_filter($plan['rooms'], fn (array $room) => $room['key'] === $line['key']), 'room_number');
            $types[] = ['key' => $line['key'], 'count' => $line['count'], 'first' => reset($numbers) ?: null, 'last' => end($numbers) ?: null];
        }

        return ['total' => count($plan['rooms']), 'types' => $types, 'skipped_numbers' => $plan['skipped']];
    }

    /**
     * Applies a preset to the hotel (FR-010–FR-014, FR-020–FR-029, FR-034).
     *
     * @param  array{property_type: string, size?: string|null, facilities?: list<string>|null}  $answers
     * @param  list<string>  $exclude
     * @param  list<array{key: string, count: int, price?: float|int|null}>  $rooms
     * @param  array{format?: string|null, settings?: array<string, mixed>|null}  $numbering
     * @return array<string, mixed> the apply response body
     *
     * @throws SetupConflict when the hotel is already set up
     * @throws ValidationException when there is nothing to create or the plan is invalid
     */
    public function apply(Hotel $hotel, User $user, array $answers, PropertyPreset $presetKey, array $exclude, array $rooms, array $numbering): array
    {
        $preset = PresetCatalog::get($presetKey, Locale::forHotel($hotel));

        try {
            return $this->applyLocked($hotel, $user, $answers, $preset, $exclude, $rooms, $numbering);
        } catch (UniqueConstraintViolationException) {
            // A room added by hand while this apply ran took one of its numbers.
            throw new SetupConflict(__('A room number was taken while setting up. Check the preview and try again.'));
        }
    }

    /**
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $answers
     * @param  list<string>  $exclude
     * @param  list<array<string, mixed>>  $rooms
     * @param  array<string, mixed>  $numbering
     * @return array<string, mixed>
     */
    private function applyLocked(Hotel $hotel, User $user, array $answers, array $preset, array $exclude, array $rooms, array $numbering): array
    {
        return DB::transaction(function () use ($hotel, $user, $answers, $preset, $exclude, $rooms, $numbering) {
            $hotel = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $setup = $this->setupOf($hotel);

            if ($setup?->isCompleted()) {
                throw new SetupConflict(__('This hotel has already been set up.'));
            }

            $existing = $this->existing($hotel, $preset);
            $this->assertRoomsKept($preset, $exclude, $existing, $rooms);
            $toCreate = $this->toCreate($preset, $exclude, $existing);
            $plan = $this->planRooms($hotel, $preset, $rooms, $numbering);

            if ($this->counts($toCreate) === array_fill_keys(array_keys($this->counts($toCreate)), 0) && $plan['rooms'] === []) {
                throw ValidationException::withMessages(['exclude' => __('Nothing is left to create. Skip the setup instead.')]);
            }

            // The plan's room limit (spec 044): the whole batch, or none of it.
            app(PlanLimits::class)->assertCanAddRooms($hotel, count($plan['rooms']));

            $prices = [];
            foreach ($rooms as $line) {
                $prices[$line['key']] = (float) ($line['price'] ?? 0);
            }

            [$ids, $created] = EventLogger::withoutRecording(
                fn () => $this->createRecords($hotel, $toCreate, $existing, $prices, $plan['rooms']),
            );

            $filled = $this->fillSettings($hotel, $preset, $ids);

            $setup ??= new HotelSetup(['hotel_id' => $hotel->id]);
            $setup->fill([
                'status' => HotelSetupStatus::COMPLETED,
                'preset' => $preset['key'],
                'answers' => [
                    'property_type' => $answers['property_type'],
                    'size' => $answers['size'] ?? null,
                    'facilities' => array_values($answers['facilities'] ?? []),
                ],
                'room_plan' => ['rooms' => $rooms, 'numbering' => $numbering],
                'created_records' => $created,
                'settings_filled' => $filled,
                'applied_by' => $user->id,
                'applied_at' => now(),
            ])->save();

            $createdCounts = array_map('count', $created);
            $existingItems = $this->existingItems($preset, $exclude, $existing);

            EventLogger::record($setup, 'applied', context: [
                'preset' => $preset['key']->value,
                'property_type' => $answers['property_type'],
                'size' => $answers['size'] ?? null,
                'facilities' => implode(',', $answers['facilities'] ?? []),
                ...$this->prefixed('created_', $createdCounts),
                ...$this->prefixed('existing_', $this->countsByKind($existingItems)),
            ]);

            return [
                'setup' => $setup,
                'created' => $this->plural($createdCounts),
                'existing' => array_map(fn (array $item) => ['key' => $item['key'], 'name' => $item['name']], $existingItems),
                'rooms' => $this->roomsByType($plan['rooms']),
                'settings_filled' => array_keys($filled),
                'next_steps' => $this->nextSteps($hotel, $created),
            ];
        });
    }

    /**
     * "I'll set up myself" (FR-035): no more reminders, the wizard stays open.
     *
     * @throws SetupConflict when the hotel is already set up
     */
    public function dismiss(Hotel $hotel): HotelSetup
    {
        return DB::transaction(function () use ($hotel) {
            Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $setup = $this->setupOf($hotel);

            if ($setup?->isCompleted()) {
                throw new SetupConflict(__('This hotel has already been set up.'));
            }

            $setup ??= HotelSetup::create(['hotel_id' => $hotel->id, 'status' => HotelSetupStatus::NOT_COMPLETED]);

            if ($setup->reminder_dismissed_at === null) {
                $setup->update(['reminder_dismissed_at' => now()]);
                EventLogger::record($setup, 'reminder_dismissed');
            }

            return $setup;
        });
    }

    /**
     * What stops an undo (FR-030, research R5). Deleted reservations, tasks
     * and bookings count: they still refer to the hotel's room types and
     * categories.
     *
     * @return list<array{kind: string, count: int}>
     */
    public function blockers(Hotel $hotel, HotelSetup $setup): array
    {
        $created = $setup->created_records ?? [];
        $ids = fn (string $kind) => $created[$kind] ?? [];
        $inHotel = fn (string $model) => $model::withoutGlobalScope('hotel')->withTrashed()->where('hotel_id', $hotel->id);

        $counts = [
            'reservations' => $inHotel(Reservation::class)->count(),
            'tasks' => $inHotel(Task::class)->count(),
            'bookings' => $inHotel(Booking::class)->count(),
            'staff_role_holders' => $ids('staff_role') === [] ? 0 : User::query()->whereIn('staff_role_id', $ids('staff_role'))->count(),
            'team_members' => $ids('team') === [] ? 0 : User::query()->whereIn('team_id', $ids('team'))->count(),
            'activities' => $ids('activity_category') === [] ? 0 : $inHotel(Activity::class)->whereIn('category_id', $ids('activity_category'))->count(),
            'rooms_added_by_hand' => $ids('room_type') === [] ? 0 : Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)
                ->whereIn('room_type_id', $ids('room_type'))->whereNotIn('id', $ids('room'))->count(),
            'task_categories_added_by_hand' => $ids('team') === [] ? 0 : TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)
                ->whereIn('team_id', $ids('team'))->whereNotIn('id', $ids('task_category'))->count(),
        ];

        $blockers = [];
        foreach ($counts as $kind => $count) {
            if ($count > 0) {
                $blockers[] = ['kind' => $kind, 'count' => $count];
            }
        }

        return $blockers;
    }

    /**
     * Removes exactly what the preset created (FR-030, FR-031, FR-033).
     *
     * @return array{setup: HotelSetup, removed: array<string, int>}
     *
     * @throws SetupConflict when the hotel is not set up or something depends on the setup
     */
    public function undo(Hotel $hotel): array
    {
        return DB::transaction(function () use ($hotel) {
            $hotel = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $setup = $this->setupOf($hotel);

            if (! $setup?->isCompleted()) {
                throw new SetupConflict(__('This hotel has not been set up.'));
            }

            if ($blockers = $this->blockers($hotel, $setup)) {
                throw new SetupConflict(__('The setup is already in use and cannot be undone.'), $blockers);
            }

            $created = $setup->created_records ?? [];
            $ids = fn (string $kind) => $created[$kind] ?? [];
            $scoped = fn (string $model) => $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id);

            $removed = EventLogger::withoutRecording(fn () => [
                // Children first, so no foreign key is left pointing at a removed row.
                'room' => $scoped(Room::class)->whereIn('id', $ids('room'))->delete(),
                'room_type' => $scoped(RoomType::class)->withTrashed()->whereIn('id', $ids('room_type'))->forceDelete(),
                'task_category' => $scoped(TaskCategory::class)->whereIn('id', $ids('task_category'))->delete(),
                'staff_role' => $scoped(StaffRole::class)->withTrashed()->whereIn('id', $ids('staff_role'))->forceDelete(),
                'activity_category' => $scoped(ActivityCategory::class)->whereIn('id', $ids('activity_category'))->delete(),
                'team' => $scoped(Team::class)->whereIn('id', $ids('team'))->delete(),
            ]);

            // A setting the apply filled that still holds what it wrote, and any
            // pointing at a removed record (the foreign keys null those too;
            // this keeps the model fresh). An owner's later choice stays.
            $removedIds = array_merge($ids('team'), $ids('task_category'));
            $filled = $setup->settings_filled ?? [];
            $clear = [];
            foreach (PresetCatalog::SETTINGS as $column) {
                $current = $hotel->{$column};
                if ($current !== null && (($filled[$column] ?? null) === $current || in_array($current, $removedIds, true))) {
                    $clear[$column] = null;
                }
            }
            if ($clear !== []) {
                $hotel->forceFill($clear)->saveQuietly();
            }

            $preset = $setup->preset;
            $setup->update([
                'status' => HotelSetupStatus::NOT_COMPLETED,
                'preset' => null,
                'answers' => null,
                'room_plan' => null,
                'created_records' => null,
                'settings_filled' => null,
                'applied_by' => null,
                'applied_at' => null,
            ]);

            EventLogger::record($setup, 'undone', context: [
                'preset' => $preset?->value,
                ...$this->prefixed('removed_', $removed),
            ]);

            return ['setup' => $setup, 'removed' => $this->plural($removed)];
        });
    }

    /**
     * Records of the preset that already exist in the hotel, by item key
     * (research R6): same kind, same name ignoring case, in either language
     * (spec 053); a task category also under the same team.
     *
     * @param  array<string, mixed>  $preset
     * @return array<string, string> item key => record id
     */
    private function existing(Hotel $hotel, array $preset): array
    {
        $byName = fn (string $model) => $model::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->get(['id', 'name'])
            ->mapWithKeys(fn ($record) => [Str::lower($record->name) => $record->id])->all();

        $roomTypes = $byName(RoomType::class);
        $teams = $byName(Team::class);
        $staffRoles = $byName(StaffRole::class);
        $activityCategories = $byName(ActivityCategory::class);
        $categories = TaskCategory::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->get(['id', 'name', 'team_id'])
            ->mapWithKeys(fn (TaskCategory $category) => [$category->team_id.'|'.Str::lower($category->name) => $category->id])->all();

        $locale = Locale::forHotel($hotel);
        $found = [];
        $match = function (array $items, array $index, string $prefix = '') use (&$found, $locale): void {
            foreach ($items as $item) {
                foreach (PresetCatalog::names($item['key'], $locale) as $name) {
                    if ($id = $index[$prefix.Str::lower($name)] ?? null) {
                        $found[$item['key']] = $id;

                        break;
                    }
                }
            }
        };

        $match($preset['room_types'], $roomTypes);
        $match($preset['teams'], $teams);
        $match($preset['staff_roles'], $staffRoles);
        $match($preset['activity_categories'], $activityCategories);

        foreach ($preset['teams'] as $team) {
            if ($teamId = $found[$team['key']] ?? null) {
                $match($team['task_categories'], $categories, $teamId.'|');
            }
        }

        return $found;
    }

    /**
     * The keys left out once the team cascade is applied (FR-009). An item
     * that already exists cannot be left out: it stays as it is.
     *
     * @param  array<string, mixed>  $preset
     * @param  list<string>  $exclude
     * @param  array<string, string>  $existing
     * @return array<string, true>
     */
    private function excluded(array $preset, array $exclude, array $existing): array
    {
        $excluded = [];

        foreach ($exclude as $key) {
            if (! isset($existing[$key])) {
                $excluded[$key] = true;
            }
        }

        foreach ($preset['teams'] as $team) {
            if (isset($excluded[$team['key']])) {
                foreach ($team['task_categories'] as $category) {
                    if (! isset($existing[$category['key']])) {
                        $excluded[$category['key']] = true;
                    }
                }
            }
        }

        return $excluded;
    }

    /**
     * The preset items to create: kept and not already in the hotel.
     *
     * @param  array<string, mixed>  $preset
     * @param  list<string>  $exclude
     * @param  array<string, string>  $existing
     * @return array<string, list<array<string, mixed>>> kind => items (task categories carry their team key)
     */
    private function toCreate(array $preset, array $exclude, array $existing): array
    {
        $excluded = $this->excluded($preset, $exclude, $existing);
        $keep = fn (array $item) => ! isset($excluded[$item['key']]) && ! isset($existing[$item['key']]);

        $categories = [];
        foreach ($preset['teams'] as $team) {
            foreach ($team['task_categories'] as $category) {
                if ($keep($category)) {
                    $categories[] = [...$category, 'team_key' => $team['key']];
                }
            }
        }

        return [
            'team' => array_values(array_filter($preset['teams'], $keep)),
            'task_category' => $categories,
            'room_type' => array_values(array_filter($preset['room_types'], $keep)),
            'staff_role' => array_values(array_filter($preset['staff_roles'], $keep)),
            'activity_category' => array_values(array_filter($preset['activity_categories'], $keep)),
        ];
    }

    /**
     * The kept preset items that already exist in the hotel, in catalog order.
     *
     * @param  array<string, mixed>  $preset
     * @param  list<string>  $exclude
     * @param  array<string, string>  $existing
     * @return list<array{key: string, name: string, kind: string}>
     */
    private function existingItems(array $preset, array $exclude, array $existing): array
    {
        $items = [];
        $add = function (string $kind, array $item) use (&$items, $existing): void {
            if (isset($existing[$item['key']])) {
                $items[] = ['key' => $item['key'], 'name' => $item['name'], 'kind' => $kind];
            }
        };

        foreach ($preset['teams'] as $team) {
            $add('team', $team);
            foreach ($team['task_categories'] as $category) {
                $add('task_category', $category);
            }
        }
        foreach (['room_types' => 'room_type', 'staff_roles' => 'staff_role', 'activity_categories' => 'activity_category'] as $list => $kind) {
            foreach ($preset[$list] as $item) {
                $add($kind, $item);
            }
        }

        return $items;
    }

    /**
     * Writes the records, in dependency order.
     *
     * @param  array<string, list<array<string, mixed>>>  $toCreate
     * @param  array<string, string>  $existing
     * @param  array<string, float>  $prices  room type key => price
     * @param  list<array{key: string, room_number: string, floor: string|null, building: string|null}>  $plannedRooms
     * @return array{0: array<string, string>, 1: array<string, list<string>>} item key => id (created and existing), and the created ids by kind
     */
    private function createRecords(Hotel $hotel, array $toCreate, array $existing, array $prices, array $plannedRooms): array
    {
        $ids = $existing;
        $created = array_fill_keys(self::KINDS, []);

        foreach ($toCreate['team'] as $team) {
            $record = Team::create(['hotel_id' => $hotel->id, 'name' => $team['name'], 'description' => $team['description'], 'is_active' => true]);
            $ids[$team['key']] = $created['team'][] = $record->id;
        }

        foreach ($toCreate['task_category'] as $category) {
            $record = TaskCategory::create([
                'hotel_id' => $hotel->id,
                'team_id' => $ids[$category['team_key']],
                'name' => $category['name'],
                'description' => $category['description'],
            ]);
            $ids[$category['key']] = $created['task_category'][] = $record->id;
        }

        foreach ($toCreate['room_type'] as $type) {
            $record = RoomType::create([
                'hotel_id' => $hotel->id,
                'name' => $type['name'],
                'description' => $type['description'],
                'max_occupancy' => $type['max_occupancy'],
                'adult_capacity' => $type['adult_capacity'],
                'child_capacity' => $type['child_capacity'],
                'bed_configuration' => ['beds' => $type['beds']],
                'amenities' => [],
                'base_price' => $prices[$type['key']] ?? 0,
                'is_active' => true,
            ]);
            $ids[$type['key']] = $created['room_type'][] = $record->id;
        }

        foreach ($toCreate['staff_role'] as $role) {
            $record = StaffRole::create([
                'hotel_id' => $hotel->id,
                'name' => $role['name'],
                'description' => $role['description'],
                'permissions' => array_map(fn ($permission) => $permission->value, $role['permissions']),
            ]);
            $ids[$role['key']] = $created['staff_role'][] = $record->id;
        }

        foreach ($toCreate['activity_category'] as $category) {
            $record = ActivityCategory::create([
                'hotel_id' => $hotel->id,
                'name' => $category['name'],
                // From the key: an Arabic name would leave it empty.
                'slug' => Str::slug(Str::after($category['key'], '.')),
                'description' => $category['description'],
            ]);
            $ids[$category['key']] = $created['activity_category'][] = $record->id;
        }

        // Rooms in bulk: up to 1,000 of them, with no model events to run
        // beyond the audit, which is paused here anyway. Values match
        // RoomController::store (available and clean).
        $now = now();
        foreach (array_chunk($plannedRooms, self::ROOM_BATCH) as $batch) {
            $rows = [];

            foreach ($batch as $room) {
                $id = (string) Str::uuid();
                $created['room'][] = $id;
                $rows[] = [
                    'id' => $id,
                    'hotel_id' => $hotel->id,
                    'room_number' => $room['room_number'],
                    'room_type_id' => $ids[$room['key']],
                    'floor' => $room['floor'],
                    'building' => $room['building'],
                    'status' => RoomStatusesEnum::AVAILABLE->value,
                    'housekeeping_status' => HousekeepingStatusesEnum::CLEAN->value,
                    'housekeeping_status_changed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            Room::withoutGlobalScope('hotel')->insert($rows);
        }

        return [$ids, $created];
    }

    /**
     * Points each empty housekeeping and maintenance setting at the record
     * the preset names (FR-029). A set one is never overwritten.
     *
     * @param  array<string, mixed>  $preset
     * @param  array<string, string>  $ids
     * @return array<string, string> the columns filled => the id written
     */
    private function fillSettings(Hotel $hotel, array $preset, array $ids): array
    {
        $changes = [];

        foreach ($preset['settings'] as $column => $key) {
            if ($hotel->{$column} === null && isset($ids[$key])) {
                $changes[$column] = $ids[$key];
            }
        }

        if ($changes !== []) {
            $hotel->forceFill($changes)->saveQuietly();
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $preset
     * @param  list<array{key: string, count: int, price?: float|int|null}>  $rooms
     * @param  array{format?: string|null, settings?: array<string, mixed>|null}  $numbering
     * @return array{rooms: list<array{key: string, room_number: string, floor: string|null, building: string|null}>, skipped: list<string>}
     */
    private function planRooms(Hotel $hotel, array $preset, array $rooms, array $numbering): array
    {
        $ordered = $this->ordered($preset, $rooms);

        if (array_sum(array_column($ordered, 'count')) === 0) {
            return ['rooms' => [], 'skipped' => []];
        }

        $taken = Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->pluck('room_number')->filter()->values()->all();

        return $this->planner->plan(
            $ordered,
            RoomNumberingFormat::from($numbering['format'] ?? RoomNumberingFormat::AUTOMATIC->value),
            $numbering['settings'] ?? [],
            array_column($preset['room_types'], 'prefix_code', 'key'),
            $taken,
        );
    }

    /**
     * The room plan in catalog order.
     *
     * @param  array<string, mixed>  $preset
     * @param  list<array{key: string, count: int}>  $rooms
     * @return list<array{key: string, count: int}>
     */
    private function ordered(array $preset, array $rooms): array
    {
        $counts = array_column($rooms, 'count', 'key');
        $ordered = [];

        foreach ($preset['room_types'] as $type) {
            if (array_key_exists($type['key'], $counts)) {
                $ordered[] = ['key' => $type['key'], 'count' => (int) $counts[$type['key']]];
            }
        }

        return $ordered;
    }

    /**
     * Rooms can be added only to a room type that is kept (FR-023).
     *
     * @param  array<string, mixed>  $preset
     * @param  list<string>  $exclude
     * @param  array<string, string>  $existing
     * @param  list<array{key: string, count: int}>  $rooms
     */
    private function assertRoomsKept(array $preset, array $exclude, array $existing, array $rooms): void
    {
        $excluded = $this->excluded($preset, $exclude, $existing);

        foreach ($rooms as $i => $line) {
            if (isset($excluded[$line['key']])) {
                throw ValidationException::withMessages(["rooms.{$i}.key" => __('The room type :key was left out.', ['key' => $line['key']])]);
            }
        }
    }

    /**
     * @param  list<array{key: string, room_number: string}>  $rooms
     * @return list<array{key: string, numbers: list<string>}>
     */
    private function roomsByType(array $rooms): array
    {
        $byType = [];
        foreach ($rooms as $room) {
            $byType[$room['key']][] = $room['room_number'];
        }

        return array_map(fn (string $key, array $numbers) => ['key' => $key, 'numbers' => $numbers], array_keys($byType), $byType);
    }

    /**
     * The hints shown after setup (FR-014): room types still at 0, and rooms
     * to add when none were.
     *
     * @param  array<string, list<string>>  $created
     * @return list<array<string, mixed>>
     */
    private function nextSteps(Hotel $hotel, array $created): array
    {
        $steps = [];

        $unpriced = $created['room_type'] === [] ? [] : RoomType::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)
            ->whereIn('id', $created['room_type'])->where('base_price', 0)->orderBy('name')->pluck('name')->all();

        if ($unpriced !== []) {
            $steps[] = ['kind' => 'set_prices', 'room_types' => $unpriced];
        }

        if ($created['room'] === []) {
            $steps[] = ['kind' => 'add_rooms'];
        }

        return $steps;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $toCreate
     * @return array<string, int> plural kind => count, rooms excluded
     */
    private function counts(array $toCreate): array
    {
        return [
            'room_types' => count($toCreate['room_type']),
            'teams' => count($toCreate['team']),
            'task_categories' => count($toCreate['task_category']),
            'staff_roles' => count($toCreate['staff_role']),
            'activity_categories' => count($toCreate['activity_category']),
        ];
    }

    /**
     * @param  list<array{kind: string}>  $items
     * @return array<string, int>
     */
    private function countsByKind(array $items): array
    {
        $counts = array_fill_keys(['team', 'task_category', 'room_type', 'staff_role', 'activity_category'], 0);
        foreach ($items as $item) {
            $counts[$item['kind']]++;
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $counts  singular kind => count
     * @return array<string, int> plural kind => count
     */
    private function plural(array $counts): array
    {
        $plural = [];
        foreach (self::KINDS as $kind) {
            $plural[$kind === 'activity_category' ? 'activity_categories' : ($kind === 'task_category' ? 'task_categories' : $kind.'s')] = $counts[$kind] ?? 0;
        }

        return $plural;
    }

    /**
     * Event context keys, one per kind (context values must be single values).
     *
     * @param  array<string, int>  $counts  singular kind => count
     * @return array<string, int>
     */
    private function prefixed(string $prefix, array $counts): array
    {
        $out = [];
        foreach ($this->plural($counts) as $kind => $count) {
            $out[$prefix.$kind] = $count;
        }

        return $out;
    }
}
