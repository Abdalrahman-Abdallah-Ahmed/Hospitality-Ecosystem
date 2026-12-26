<?php

/*
| Words the backend puts inside its own sentences (spec 053), read through
| App\Support\Localization\Words. In English they are the stored codes, so
| those sentences read as they always have.
*/

return [
    'and' => ' and ',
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
];
