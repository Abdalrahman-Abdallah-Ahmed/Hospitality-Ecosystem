<?php

/*
| Words the backend puts inside its own sentences (spec 053), read through
| App\Support\Localization\Words. In English they are the stored codes, so
| those sentences read as they always have.
*/

return [
    'or' => ' or ',
    'and' => ' and ',
    'comma' => ', ',
    'list_separator' => '; ',
    'unassigned' => 'unassigned',

    'relations' => [
        'activities' => 'activities',
        'activity' => 'activity',
        'activityCategories' => 'activityCategories',
        'guests' => 'guests',
        'guest' => 'guest',
        'reservations' => 'reservations',
        'reservation' => 'reservation',
        'roomTypes' => 'roomTypes',
        'rooms' => 'rooms',
        'stays' => 'stays',
        'stay' => 'stay',
        'taskCategories' => 'taskCategories',
        'tasks' => 'tasks',
        'teams' => 'teams',
        'users' => 'users',
    ],

    'reservation_status' => [
        'pending' => 'pending',
        'confirmed' => 'confirmed',
        'checked_in' => 'checked_in',
        'checked_out' => 'checked_out',
        'cancelled' => 'cancelled',
        'no_show' => 'no_show',
    ],

    'stay_status' => [
        'expected' => 'expected',
        'in_house' => 'in_house',
        'departed' => 'departed',
        'cancelled' => 'cancelled',
        'no_show' => 'no_show',
    ],

    'booking_status' => [
        'pending' => 'pending',
        'confirmed' => 'confirmed',
        'realised' => 'realised',
        'cancelled' => 'cancelled',
        'no_show' => 'no_show',
    ],

    'recommendation_status' => [
        'pending' => 'pending',
        'pending_approval' => 'pending_approval',
        'approved' => 'approved',
        'rejected_by_admin' => 'rejected_by_admin',
        'sent' => 'sent',
        'accepted' => 'accepted',
        'rejected' => 'rejected',
        'purchased' => 'purchased',
        'ignored' => 'ignored',
        'expired' => 'expired',
        'cancelled' => 'cancelled',
    ],

    'housekeeping_statuses_enum' => [
        'dirty' => 'dirty',
        'cleaning' => 'cleaning',
        'clean' => 'clean',
        'inspected' => 'inspected',
    ],

    'housekeeping_kind' => [
        'cleaning' => 'cleaning',
        'inspection' => 'inspection',
    ],

    'weekdays' => [
        'monday' => 'monday',
        'tuesday' => 'tuesday',
        'wednesday' => 'wednesday',
        'thursday' => 'thursday',
        'friday' => 'friday',
        'saturday' => 'saturday',
        'sunday' => 'sunday',
    ],

    'every_weekday' => [
        'monday' => 'Mondays',
        'tuesday' => 'Tuesdays',
        'wednesday' => 'Wednesdays',
        'thursday' => 'Thursdays',
        'friday' => 'Fridays',
        'saturday' => 'Saturdays',
        'sunday' => 'Sundays',
    ],

    'hour_unit' => 'h',

    // The room numbering settings (RoomNumberPlanner::formats()).
    'numbering' => [
        'start' => 'start',
        'pad' => 'pad',
        'first_floor' => 'first_floor',
        'per_floor' => 'per_floor',
        'first_block' => 'first_block',
        'per_block' => 'per_block',
    ],

    // The teams and task categories the operations settings name.
    'operations' => [
        'housekeeping' => 'housekeeping',
        'maintenance' => 'maintenance',
        'cleaning' => 'cleaning',
        'inspection' => 'inspection',
    ],

    'plan_limits' => [
        'max_hotels' => 'max_hotels',
        'max_rooms_per_hotel' => 'max_rooms_per_hotel',
    ],

    'import_outcomes' => [
        'imported' => 'imported',
        'skipped' => 'skipped',
        'duplicate' => 'duplicate',
        'invalid' => 'invalid',
        'unresolved' => 'unresolved',
    ],

    // Where a reservation import stopped.
    'import_stage' => [
        'start' => 'start',
        'parse' => 'parse',
        'normalize' => 'normalize',
        'validate' => 'validate',
        'map' => 'map',
        'import' => 'import',
        'report' => 'report',
    ],

    // What an import sentence names besides its fields (ImportFields).
    'import_parts' => [
        'guest' => 'guest',
        'rooms' => 'rooms',
        'primary guest' => 'primary guest',
    ],

    // The headings of the sales template. A file may use either language.
    'sale_import_columns' => [
        'receipt_number' => 'receipt_number',
        'item' => 'item',
        'category' => 'category',
        'amount' => 'amount',
        'time' => 'time',
        'currency' => 'currency',
        'room_number' => 'room_number',
        'booking_code' => 'booking_code',
    ],

    // The state of a guest memory extraction.
    'guest_memory_extraction_status' => [
        'running' => 'running',
        'pending_retry' => 'pending_retry',
        'extracted' => 'extracted',
        'skipped_no_messages' => 'skipped_no_messages',
        'skipped_disabled' => 'skipped_disabled',
        'skipped_spend_ceiling' => 'skipped_spend_ceiling',
        'skipped_subscription_inactive' => 'skipped_subscription_inactive',
        'skipped_credits_exhausted' => 'skipped_credits_exhausted',
        'failed' => 'failed',
    ],

    // The headings of the reservation import's report.
    'import_report_columns' => [
        'row_number' => 'row_number',
        'external_reference' => 'external_reference',
        'outcome' => 'outcome',
        'fields' => 'fields',
        'reason' => 'reason',
        'warning' => 'warning',
    ],

    'import_decimal_mark' => ['dot' => 'dot', 'comma' => 'comma'],
];
