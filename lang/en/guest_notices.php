<?php

/*
 * Fixed messages telling a guest how their request ended (SPEC-007). Never
 * AI-written, and never carrying task titles, descriptions or staff names.
 */
return [

    'completed' => 'Hello :first_name, your :kind request at :hotel has been taken care of. Reply here if anything else is needed.',

    'email_subject_completed' => ':hotel: your :kind request is done',

    'kinds' => [
        'housekeeping' => 'housekeeping',
        'service' => 'service',
        'maintenance' => 'maintenance',
        'room_change' => 'room change',
    ],

];
