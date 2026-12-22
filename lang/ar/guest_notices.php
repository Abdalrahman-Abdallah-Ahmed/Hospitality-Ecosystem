<?php

/*
 * Fixed messages telling a guest how their request ended (SPEC-007). Never
 * AI-written, and never carrying task titles, descriptions or staff names.
 */
return [

    'completed' => 'مرحباً :first_name، تم الانتهاء من طلب :kind الخاص بك في :hotel. يمكنك الرد هنا إذا احتجت أي شيء آخر.',

    'email_subject_completed' => ':hotel: تم الانتهاء من طلب :kind الخاص بك',

    'kinds' => [
        'housekeeping' => 'التدبير المنزلي',
        'service' => 'الخدمة',
        'maintenance' => 'الصيانة',
        'room_change' => 'تغيير الغرفة',
    ],

];
