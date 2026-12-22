<?php

/*
| The settings module (spec 039). The same keys as lang/ar/settings.php
| (constitution: English and Arabic).
*/

return [
    'sections' => [
        'general' => ['label' => 'General'],
        'operations' => ['label' => 'Operations'],
        'ai_concierge' => ['label' => 'AI concierge'],
        'bookings' => ['label' => 'Bookings'],
        'invoice' => ['label' => 'Invoice'],
        'vouchers' => ['label' => 'Vouchers'],
        'notifications' => ['label' => 'Notifications'],
        'credit_budget' => ['label' => 'Credit budget'],
        'security' => ['label' => 'Security'],
    ],

    'errors' => [
        'moved_field' => ':field has moved to the :section settings.',
        'mandatory_kind' => 'This notice is mandatory and cannot be turned off.',
        'unknown_field' => 'Unknown setting [:field].',
        'reset_hotel_only' => ':field belongs to this hotel only and cannot be reset to the account value.',
        'set_and_reset' => ':field cannot be set and reset in the same request.',
        'server_only' => ':field is set by uploading a file, not in a settings change.',
        'two_factor_failed' => 'The code is wrong or the sign-in expired. Sign in again.',
        'two_factor_enrollment_required' => 'Set up two-factor login to continue.',
        'two_factor_reset_self' => 'To turn off your own two-factor login, use your security settings and confirm your password.',
    ],
];
