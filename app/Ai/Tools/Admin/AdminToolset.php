<?php

namespace App\Ai\Tools\Admin;

use App\Ai\Tools\AssignRoomsTool;
use App\Ai\Tools\CancelReservationTool;
use App\Ai\Tools\CheckInTool;
use App\Ai\Tools\CheckOutTool;
use App\Ai\Tools\CreateActivityBookingTool;
use App\Ai\Tools\CreateActivityTool;
use App\Ai\Tools\CreateGuestTool;
use App\Ai\Tools\CreateKnowledgeArticleTool;
use App\Ai\Tools\CreateReservationTool;
use App\Ai\Tools\CreateRoomTool;
use App\Ai\Tools\CreateTaskTool;
use App\Ai\Tools\DecideBookingCancellationTool;
use App\Ai\Tools\DecideRecommendationTool;
use App\Ai\Tools\GetActivitiesTool;
use App\Ai\Tools\GetAvailabilityTool;
use App\Ai\Tools\GetBookingsTool;
use App\Ai\Tools\GetGuestsTool;
use App\Ai\Tools\GetGuestTool;
use App\Ai\Tools\GetHotelSettingsTool;
use App\Ai\Tools\GetHousekeepingBoardTool;
use App\Ai\Tools\GetMaintenanceTool;
use App\Ai\Tools\GetRecommendationsForReviewTool;
use App\Ai\Tools\GetReportTool;
use App\Ai\Tools\GetReservationsTool;
use App\Ai\Tools\GetReservationTool;
use App\Ai\Tools\GetRoomsTool;
use App\Ai\Tools\GetRoomTypesTool;
use App\Ai\Tools\GetStaffTool;
use App\Ai\Tools\GetStaysTool;
use App\Ai\Tools\GetTaskCategoriesTool;
use App\Ai\Tools\GetTasksTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Ai\Tools\MoveRoomTool;
use App\Ai\Tools\NoShowTool;
use App\Ai\Tools\ReportTaskIssueTool;
use App\Ai\Tools\ReturnRoomToServiceTool;
use App\Ai\Tools\SetHousekeepingStatusTool;
use App\Ai\Tools\SetRoomOutOfOrderTool;
use App\Ai\Tools\UpdateBookingStatusTool;
use App\Ai\Tools\UpdateGuestTool;
use App\Ai\Tools\UpdateKnowledgeArticleTool;
use App\Ai\Tools\UpdateOutOfOrderTool;
use App\Ai\Tools\UpdateReservationTool;
use App\Ai\Tools\UpdateTaskTool;
use App\Enums\Permission;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\KnowledgeBaseArticle;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Stay;
use App\Models\Task;
use App\Models\User;
use Laravel\Ai\Contracts\Tool;

/**
 * The single list of tools the Admin AI may call, each with the permission
 * the matching staff endpoint checks (contracts/admin-ai-tools.md). Adding a
 * tool means adding an entry here; the architecture test reads this list, so
 * a tool cannot reach the advisor without a declared permission, and a write
 * cannot reach it without naming the audited models it changes.
 *
 * Deliberately absent: deleting anything, and writing users, staff roles,
 * permissions, hotel settings, policies, documents, global knowledge or the
 * transaction ledger (FR-018, FR-019, FR-021, FR-022); and reading guest
 * messages, which are shown only in the dashboard's conversation viewer
 * (SPEC-082 FR-033).
 */
class AdminToolset
{
    /**
     * The tools for one turn: every tool, or with a choice only those in its
     * groups (spec 041), in the same order and behind the same guard.
     *
     * @return list<GuardedTool>
     */
    public static function for(User $user, ?string $conversationId = null, string $locale = 'en', ?ToolChoice $choice = null): array
    {
        $hotel = $user->hotel;
        $entries = array_values(array_filter(
            self::entries($hotel, $user),
            fn (array $entry) => $choice === null || $choice->includes($entry['groups']),
        ));

        return array_map(fn (array $entry) => new GuardedTool(
            inner: $entry['tool'],
            hotel: $hotel,
            user: $user,
            kind: $entry['kind'],
            permissions: $entry['permissions'] ?? [],
            adminOnly: $entry['adminOnly'] ?? false,
            selfChecked: $entry['selfChecked'] ?? false,
            writes: $entry['writes'] ?? [],
            conversationId: $conversationId,
            locale: $locale,
        ), $entries);
    }

    /**
     * The groups each tool belongs to, by the name the model sees, built
     * from unsaved models so it touches no database.
     *
     * @return array<string, list<ToolGroup>>
     */
    public static function groupsByTool(): array
    {
        return self::$groupsByTool ??= self::buildGroupsByTool();
    }

    /** @var array<string, list<ToolGroup>>|null The membership never changes within a process. */
    private static ?array $groupsByTool = null;

    /**
     * @return array<string, list<ToolGroup>>
     */
    private static function buildGroupsByTool(): array
    {
        $user = new User;
        $user->setRelation('hotel', new Hotel);

        $groups = [];

        foreach (self::entries($user->hotel, $user) as $entry) {
            $groups[class_basename($entry['tool'])] = $entry['groups'];
        }

        return $groups;
    }

    /**
     * @return list<array{tool: Tool, groups: list<ToolGroup>, kind: string, permissions?: list<Permission>, adminOnly?: bool, selfChecked?: bool, writes?: list<class-string>}>
     */
    private static function entries(Hotel $hotel, User $user): array
    {
        return [
            // Read: operations.
            self::read(new KnowledgeSearchTool($hotel), [ToolGroup::CORE], Permission::KNOWLEDGE_BASE_ARTICLES_VIEW),
            self::read(new GetGuestsTool($hotel), [ToolGroup::CORE], Permission::GUESTS_VIEW),
            self::read(new GetGuestTool($hotel), [ToolGroup::CORE], Permission::GUESTS_VIEW),
            self::read(new GetReservationsTool($hotel, paged: true), [ToolGroup::RESERVATIONS_STAYS], Permission::RESERVATIONS_VIEW),
            self::read(new GetReservationTool($hotel), [ToolGroup::CORE], Permission::RESERVATIONS_VIEW),
            self::read(new GetRoomTypesTool($hotel), [ToolGroup::RESERVATIONS_STAYS, ToolGroup::ROOMS_HOUSEKEEPING], Permission::ROOM_TYPES_VIEW),
            self::read(new GetRoomsTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], Permission::ROOMS_VIEW),
            self::read(new GetAvailabilityTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], Permission::AVAILABILITY_VIEW),
            self::read(new GetStaysTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], Permission::STAYS_VIEW),
            self::read(new GetTasksTool($hotel, paged: true), [ToolGroup::TASKS_MAINTENANCE], Permission::TASKS_VIEW),
            self::read(new GetTaskCategoriesTool($hotel), [ToolGroup::TASKS_MAINTENANCE], Permission::TASK_CATEGORIES_VIEW),
            self::read(new GetHousekeepingBoardTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], Permission::ROOMS_VIEW),
            self::read(new GetMaintenanceTool($hotel), [ToolGroup::TASKS_MAINTENANCE], Permission::TASKS_VIEW),
            self::read(new GetActivitiesTool($hotel), [ToolGroup::ACTIVITIES_BOOKINGS], Permission::ACTIVITIES_VIEW),
            self::read(new GetBookingsTool($hotel), [ToolGroup::ACTIVITIES_BOOKINGS], Permission::BOOKINGS_VIEW),
            self::read(new GetRecommendationsForReviewTool($hotel), [ToolGroup::RECOMMENDATIONS], Permission::RECOMMENDATIONS_VIEW),

            // Read: reports. Each report checks the permission its own screen
            // needs, so the guard leaves the check to the tool.
            ['tool' => new GetReportTool($hotel, $user), 'groups' => [ToolGroup::REPORTS_STAFF], 'kind' => GuardedTool::READ, 'selfChecked' => true],

            // Read only, ever (D17): admin-only, outside the permission enum.
            ['tool' => new GetStaffTool($hotel), 'groups' => [ToolGroup::REPORTS_STAFF], 'kind' => GuardedTool::READ, 'adminOnly' => true],
            ['tool' => new GetHotelSettingsTool($hotel), 'groups' => [ToolGroup::REPORTS_STAFF], 'kind' => GuardedTool::READ, 'adminOnly' => true],

            // Write: guests and reservations.
            self::write(new CreateGuestTool($hotel), [ToolGroup::GUESTS], [Permission::GUESTS_CREATE], [Guest::class]),
            self::write(new UpdateGuestTool($hotel), [ToolGroup::GUESTS], [Permission::GUESTS_UPDATE], [Guest::class]),
            self::write(new CreateReservationTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_CREATE], [Reservation::class, ReservationRoom::class, Guest::class]),
            self::write(new UpdateReservationTool($hotel), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_UPDATE], [Reservation::class, ReservationRoom::class]),
            self::write(new CancelReservationTool($hotel), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_UPDATE], [Reservation::class, ReservationRoom::class]),
            self::write(new AssignRoomsTool($hotel), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_ASSIGN_ROOM], [ReservationRoom::class]),
            self::write(new MoveRoomTool($hotel), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_MOVE_ROOM], [Stay::class, ReservationRoom::class, Room::class]),
            self::write(new CheckInTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], [Permission::STAYS_CHECK_IN], [Stay::class, Reservation::class, Room::class]),
            self::write(new CheckOutTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], [Permission::STAYS_CHECK_OUT], [Stay::class, Reservation::class, Room::class]),
            self::write(new NoShowTool($hotel, $user), [ToolGroup::RESERVATIONS_STAYS], [Permission::RESERVATIONS_NO_SHOW], [Reservation::class, Stay::class]),

            // Write: rooms, housekeeping, maintenance, tasks.
            self::write(new CreateRoomTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], [Permission::ROOMS_CREATE], [Room::class]),
            self::write(new SetHousekeepingStatusTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], [Permission::ROOMS_UPDATE_HOUSEKEEPING_STATUS], [Room::class]),
            self::write(new SetRoomOutOfOrderTool($hotel, $user), [ToolGroup::ROOMS_HOUSEKEEPING], [Permission::ROOMS_SET_OUT_OF_ORDER], [Room::class, Task::class]),
            self::write(new UpdateOutOfOrderTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], [Permission::ROOMS_SET_OUT_OF_ORDER], [Room::class]),
            self::write(new ReturnRoomToServiceTool($hotel), [ToolGroup::ROOMS_HOUSEKEEPING], [Permission::ROOMS_SET_OUT_OF_ORDER], [Room::class, Task::class]),
            self::write(new CreateTaskTool($hotel, $user), [ToolGroup::TASKS_MAINTENANCE], [Permission::TASKS_CREATE], [Task::class]),
            self::write(new UpdateTaskTool($hotel), [ToolGroup::TASKS_MAINTENANCE], [Permission::TASKS_UPDATE], [Task::class]),
            self::write(new ReportTaskIssueTool($hotel, $user), [ToolGroup::TASKS_MAINTENANCE], [Permission::TASKS_UPDATE], [Task::class, Room::class]),

            // Write: activities and bookings.
            self::write(new CreateActivityTool($hotel), [ToolGroup::ACTIVITIES_BOOKINGS], [Permission::ACTIVITIES_CREATE], [Activity::class]),
            self::write(new CreateActivityBookingTool($hotel, $user), [ToolGroup::ACTIVITIES_BOOKINGS], [Permission::BOOKINGS_CREATE], [Booking::class]),
            self::write(new UpdateBookingStatusTool($hotel), [ToolGroup::ACTIVITIES_BOOKINGS], [Permission::BOOKINGS_UPDATE_STATUS], [Booking::class]),
            self::write(new DecideBookingCancellationTool($hotel), [ToolGroup::ACTIVITIES_BOOKINGS], [Permission::BOOKINGS_UPDATE_STATUS], [Booking::class, Task::class]),

            // Write: the hotel's own knowledge base articles only (FR-022).
            // Write: recommendation approval, one at a time and confirmed
            // (SPEC-071 FR-012); bulk decisions stay in the approval queue.
            self::write(new DecideRecommendationTool($hotel, $user), [ToolGroup::RECOMMENDATIONS], [Permission::RECOMMENDATIONS_APPROVE], [Recommendation::class]),

            self::write(new CreateKnowledgeArticleTool($hotel), [ToolGroup::KNOWLEDGE], [Permission::KNOWLEDGE_BASE_ARTICLES_CREATE], [KnowledgeBaseArticle::class]),
            self::write(new UpdateKnowledgeArticleTool($hotel), [ToolGroup::KNOWLEDGE], [Permission::KNOWLEDGE_BASE_ARTICLES_UPDATE], [KnowledgeBaseArticle::class]),
        ];
    }

    /**
     * @param  list<ToolGroup>  $groups
     */
    private static function read(Tool $tool, array $groups, Permission ...$permissions): array
    {
        return ['tool' => $tool, 'groups' => $groups, 'kind' => GuardedTool::READ, 'permissions' => $permissions];
    }

    /**
     * @param  list<ToolGroup>  $groups
     * @param  list<Permission>  $permissions
     * @param  list<class-string>  $writes
     */
    private static function write(Tool $tool, array $groups, array $permissions, array $writes): array
    {
        return ['tool' => $tool, 'groups' => $groups, 'kind' => GuardedTool::WRITE, 'permissions' => $permissions, 'writes' => $writes];
    }
}
