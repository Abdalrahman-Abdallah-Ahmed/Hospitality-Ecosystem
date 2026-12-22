<?php

namespace App\Enums;

/**
 * Everything an admin can grant an employee through a staff role.
 *
 * Only grantable permissions belong here. User management, staff roles, hotel
 * settings, the AI advisor and usage are deliberately absent: they stay with
 * admins, so no role can hand an employee the means to raise their own access.
 * The one exception is hotels.view: listing the hotels they work in, as a short
 * record with no settings.
 */
enum Permission: string
{
    case ACTIVITIES_VIEW = 'activities.view';
    case ACTIVITIES_CREATE = 'activities.create';
    case ACTIVITIES_UPDATE = 'activities.update';
    case ACTIVITIES_DELETE = 'activities.delete';
    case ACTIVITIES_EXPORT = 'activities.export';

    case ACTIVITY_CATEGORIES_VIEW = 'activity_categories.view';
    case ACTIVITY_CATEGORIES_CREATE = 'activity_categories.create';
    case ACTIVITY_CATEGORIES_UPDATE = 'activity_categories.update';
    case ACTIVITY_CATEGORIES_DELETE = 'activity_categories.delete';

    case AI_CONCIERGE_SETTINGS_VIEW = 'ai_concierge_settings.view';
    case AI_CONCIERGE_SETTINGS_UPDATE = 'ai_concierge_settings.update';

    case AI_INSIGHTS_VIEW = 'ai_insights.view';
    case AI_INSIGHTS_GENERATE = 'ai_insights.generate';

    case AVAILABILITY_VIEW = 'availability.view';

    case BOOKINGS_VIEW = 'bookings.view';
    case BOOKINGS_CREATE = 'bookings.create';
    case BOOKINGS_UPDATE = 'bookings.update';
    case BOOKINGS_UPDATE_STATUS = 'bookings.update_status';
    case BOOKINGS_OVERRIDE_CAPACITY = 'bookings.override_capacity';
    case BOOKINGS_EXPORT = 'bookings.export';

    case CONVERSATIONS_VIEW = 'conversations.view';

    case DASHBOARD_VIEW = 'dashboard.view';

    case BOOKING_SETTINGS_VIEW = 'booking_settings.view';
    case BOOKING_SETTINGS_UPDATE = 'booking_settings.update';

    case GENERAL_SETTINGS_VIEW = 'general_settings.view';
    case GENERAL_SETTINGS_UPDATE = 'general_settings.update';

    case GUESTS_VIEW = 'guests.view';
    case GUESTS_CREATE = 'guests.create';
    case GUESTS_UPDATE = 'guests.update';
    case GUESTS_DELETE = 'guests.delete';
    case GUESTS_EXPORT = 'guests.export';

    case GUEST_MEMORIES_VIEW = 'guest_memories.view';
    case GUEST_MEMORIES_DELETE = 'guest_memories.delete';

    case HISTORY_VIEW = 'history.view';

    case HOTELS_VIEW = 'hotels.view';

    case HOTEL_POLICIES_VIEW = 'hotel_policies.view';
    case HOTEL_POLICIES_CREATE = 'hotel_policies.create';
    case HOTEL_POLICIES_UPDATE = 'hotel_policies.update';
    case HOTEL_POLICIES_DELETE = 'hotel_policies.delete';

    case INVOICE_SETTINGS_VIEW = 'invoice_settings.view';
    case INVOICE_SETTINGS_UPDATE = 'invoice_settings.update';

    case KNOWLEDGE_DOCUMENTS_VIEW = 'knowledge_documents.view';
    case KNOWLEDGE_DOCUMENTS_CREATE = 'knowledge_documents.create';
    case KNOWLEDGE_DOCUMENTS_UPDATE = 'knowledge_documents.update';
    case KNOWLEDGE_DOCUMENTS_DELETE = 'knowledge_documents.delete';
    case KNOWLEDGE_DOCUMENTS_REINDEX = 'knowledge_documents.reindex';

    case KNOWLEDGE_BASE_ARTICLES_VIEW = 'knowledge_base_articles.view';
    case KNOWLEDGE_BASE_ARTICLES_CREATE = 'knowledge_base_articles.create';
    case KNOWLEDGE_BASE_ARTICLES_UPDATE = 'knowledge_base_articles.update';
    case KNOWLEDGE_BASE_ARTICLES_DELETE = 'knowledge_base_articles.delete';

    case NOTIFICATION_SETTINGS_VIEW = 'notification_settings.view';
    case NOTIFICATION_SETTINGS_UPDATE = 'notification_settings.update';

    case OPERATIONS_SETTINGS_VIEW = 'operations_settings.view';
    case OPERATIONS_SETTINGS_UPDATE = 'operations_settings.update';

    case RECOMMENDATIONS_VIEW = 'recommendations.view';
    case RECOMMENDATIONS_UPDATE = 'recommendations.update';
    case RECOMMENDATIONS_DELETE = 'recommendations.delete';
    case RECOMMENDATIONS_GENERATE = 'recommendations.generate';
    case RECOMMENDATIONS_RECORD_OUTCOME = 'recommendations.record_outcome';
    case RECOMMENDATIONS_APPROVE = 'recommendations.approve';

    case RESERVATIONS_VIEW = 'reservations.view';
    case RESERVATIONS_CREATE = 'reservations.create';
    case RESERVATIONS_UPDATE = 'reservations.update';
    case RESERVATIONS_DELETE = 'reservations.delete';
    case RESERVATIONS_IMPORT = 'reservations.import';
    case RESERVATIONS_OVERBOOK = 'reservations.overbook';
    case RESERVATIONS_NO_SHOW = 'reservations.no_show';
    case RESERVATIONS_VOUCHER = 'reservations.voucher';
    case RESERVATIONS_VOUCHER_EMAIL = 'reservations.voucher_email';
    case RESERVATIONS_ASSIGN_ROOM = 'reservations.assign_room';
    case RESERVATIONS_MOVE_ROOM = 'reservations.move_room';
    case RESERVATIONS_EXPORT = 'reservations.export';

    case ROOMS_VIEW = 'rooms.view';
    case ROOMS_CREATE = 'rooms.create';
    case ROOMS_UPDATE = 'rooms.update';
    case ROOMS_DELETE = 'rooms.delete';
    case ROOMS_UPDATE_HOUSEKEEPING_STATUS = 'rooms.update_housekeeping_status';
    case ROOMS_SET_OUT_OF_ORDER = 'rooms.set_out_of_order';

    case ROOM_TYPES_VIEW = 'room_types.view';
    case ROOM_TYPES_CREATE = 'room_types.create';
    case ROOM_TYPES_UPDATE = 'room_types.update';
    case ROOM_TYPES_DELETE = 'room_types.delete';

    case STAYS_VIEW = 'stays.view';
    case STAYS_CHECK_IN = 'stays.check_in';
    case STAYS_CHECK_OUT = 'stays.check_out';

    case TASK_CATEGORIES_VIEW = 'task_categories.view';
    case TASK_CATEGORIES_CREATE = 'task_categories.create';
    case TASK_CATEGORIES_UPDATE = 'task_categories.update';
    case TASK_CATEGORIES_DELETE = 'task_categories.delete';

    case TASKS_VIEW = 'tasks.view';
    case TASKS_CREATE = 'tasks.create';
    case TASKS_UPDATE = 'tasks.update';
    case TASKS_DELETE = 'tasks.delete';

    case TEAMS_VIEW = 'teams.view';
    case TEAMS_CREATE = 'teams.create';
    case TEAMS_UPDATE = 'teams.update';
    case TEAMS_DELETE = 'teams.delete';

    case TRANSACTIONS_VIEW = 'transactions.view';
    case TRANSACTIONS_IMPORT = 'transactions.import';
    case TRANSACTIONS_REVERSE = 'transactions.reverse';

    case VOUCHER_SETTINGS_VIEW = 'voucher_settings.view';
    case VOUCHER_SETTINGS_UPDATE = 'voucher_settings.update';

    case VOUCHER_TEMPLATES_VIEW = 'voucher_templates.view';
    case VOUCHER_TEMPLATES_CREATE = 'voucher_templates.create';
    case VOUCHER_TEMPLATES_UPDATE = 'voucher_templates.update';
    case VOUCHER_TEMPLATES_DELETE = 'voucher_templates.delete';

    /**
     * What an employee without a staff role can do: exactly the access every
     * employee had before staff roles existed, so leaving a role unassigned
     * changes nothing.
     *
     * - Guests and activities are readable because a booking taken at the desk
     *   needs a guest and an activity picked from those lists.
     * - Bookings can be taken and moved through their lifecycle by whoever is
     *   serving the guest, since only the outlet knows if the guest turned up.
     *   The same people can correct a booking's date or party size: that is a
     *   smaller act than the cancel they can already do, and it is checked
     *   against the activity's availability. Booking past an activity's
     *   capacity on purpose (bookings.override_capacity) is never a default.
     * - Recommendation outcomes are recorded by the people at the desk when a
     *   guest says no; a refusal-capture tool only admins can use captures
     *   nothing.
     * - Availability is readable because it is read-only, shows staff nothing
     *   sensitive, and anyone taking a booking needs it to avoid overselling.
     *   Overbooking on purpose (reservations.overbook) is never a default.
     * - Stays are never a default: the lists expose guest names, rooms and
     *   dates, and check-in/out change room status and occupancy, so a hotel
     *   grants them on purpose to its front-desk roles.
     * - Correcting a room's housekeeping status and taking rooms out of order
     *   are never defaults: both change which rooms can be sold.
     * - Assigning rooms and moving guests between rooms are never defaults:
     *   they decide where guests sleep and which rooms can be given to others
     *   (spec 020).
     * - Vouchers and voucher templates are never defaults: a voucher is a
     *   document proving a booking, with guest names and dates, and emailing
     *   it sends guest data outside the system (SPEC-013).
     * - Knowledge documents are never a default, not even viewing: whatever is
     *   uploaded, corrected or switched on is what the guest AI tells guests.
     * - Approving recommendations is never a default: it decides what the hotel
     *   tells guests, so employees only get it through a staff role.
     * - Reading guest conversations and viewing or deleting guest memories are
     *   never defaults: both are protected guest data, which regular staff must
     *   not receive automatically (constitution, Conversations and Guest
     *   Memories).
     * - Settings sections are never defaults: they change how the hotel runs
     *   and what the AI tells guests, so a hotel grants them on purpose
     *   (spec 039).
     * - Exporting reservations, activities, bookings or guests is never a
     *   default, not even with the matching view permission: an export takes
     *   guest data out of the system in bulk (spec 021).
     *
     * @return list<self>
     */
    public static function employeeDefaults(): array
    {
        return [
            self::ACTIVITIES_VIEW,
            self::AVAILABILITY_VIEW,
            self::BOOKINGS_VIEW,
            self::BOOKINGS_CREATE,
            self::BOOKINGS_UPDATE,
            self::BOOKINGS_UPDATE_STATUS,
            self::DASHBOARD_VIEW,
            self::GUESTS_VIEW,
            self::RECOMMENDATIONS_RECORD_OUTCOME,
        ];
    }

    /**
     * The resource this permission is about, e.g. `guests`.
     */
    public function group(): string
    {
        return strstr($this->value, '.', true);
    }

    /**
     * What it allows on that resource, e.g. `view` or `update_status`.
     */
    public function action(): string
    {
        return substr(strrchr($this->value, '.'), 1);
    }
}
