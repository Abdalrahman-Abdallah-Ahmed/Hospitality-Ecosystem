<?php

/*
| Words the backend puts inside its own sentences (spec 053), Arabic. The same
| keys as lang/en/words.php.
*/

return [
    'and' => ' و',
    'list_separator' => '؛ ',
    'unassigned' => 'دون غرفة محددة',

    'relations' => [
        'activities' => 'النشاط',
        'activity' => 'النشاط',
        'activityCategories' => 'فئة النشاط',
        'guests' => 'النزيل',
        'guest' => 'النزيل',
        'reservations' => 'الحجز',
        'reservation' => 'الحجز',
        'roomTypes' => 'نوع الغرفة',
        'rooms' => 'الغرفة',
        'stays' => 'الإقامة',
        'stay' => 'الإقامة',
        'taskCategories' => 'فئة المهمة',
        'tasks' => 'المهمة',
        'teams' => 'الفريق',
        'users' => 'المستخدم',
    ],

    'reservation_status' => [
        'pending' => 'قيد الانتظار',
        'confirmed' => 'مؤكد',
        'checked_in' => 'تم تسجيل الوصول',
        'checked_out' => 'تم تسجيل المغادرة',
        'cancelled' => 'ملغى',
        'no_show' => 'عدم حضور',
    ],

    'stay_status' => [
        'expected' => 'بانتظار الوصول',
        'in_house' => 'النزيل في الفندق',
        'departed' => 'غادر النزيل',
        'cancelled' => 'ملغاة',
        'no_show' => 'عدم حضور',
    ],

    'booking_status' => [
        'pending' => 'قيد الانتظار',
        'confirmed' => 'مؤكد',
        'realised' => 'تم الحضور',
        'cancelled' => 'ملغى',
        'no_show' => 'عدم حضور',
    ],

    'recommendation_status' => [
        'pending' => 'قيد الانتظار',
        'pending_approval' => 'بانتظار الاعتماد',
        'approved' => 'معتمدة',
        'rejected_by_admin' => 'لم تُعتمد',
        'sent' => 'مرسلة',
        'accepted' => 'مقبولة',
        'rejected' => 'مرفوضة',
        'purchased' => 'تم الشراء',
        'ignored' => 'لم يُرد عليها',
        'expired' => 'انتهت صلاحيتها',
        'cancelled' => 'ملغاة',
    ],

    'housekeeping_statuses_enum' => [
        'dirty' => 'غير نظيفة',
        'cleaning' => 'قيد التنظيف',
        'clean' => 'نظيفة',
        'inspected' => 'تم فحصها',
    ],

    'housekeeping_kind' => [
        'cleaning' => 'تنظيف',
        'inspection' => 'فحص',
    ],

    'weekdays' => [
        'monday' => 'الاثنين',
        'tuesday' => 'الثلاثاء',
        'wednesday' => 'الأربعاء',
        'thursday' => 'الخميس',
        'friday' => 'الجمعة',
        'saturday' => 'السبت',
        'sunday' => 'الأحد',
    ],

    'every_weekday' => [
        'monday' => 'أيام الاثنين',
        'tuesday' => 'أيام الثلاثاء',
        'wednesday' => 'أيام الأربعاء',
        'thursday' => 'أيام الخميس',
        'friday' => 'أيام الجمعة',
        'saturday' => 'أيام السبت',
        'sunday' => 'أيام الأحد',
    ],

    'hour_unit' => ' ساعة',

    // The room numbering settings (RoomNumberPlanner::formats()).
    'numbering' => [
        'start' => 'رقم البداية',
        'pad' => 'عدد خانات الرقم',
        'first_floor' => 'الطابق الأول',
        'per_floor' => 'عدد الغرف في الطابق',
        'first_block' => 'المبنى الأول',
        'per_block' => 'عدد الغرف في المبنى',
    ],

    // The teams and task categories the operations settings name.
    'operations' => [
        'housekeeping' => 'التدبير المنزلي',
        'maintenance' => 'الصيانة',
        'cleaning' => 'التنظيف',
        'inspection' => 'الفحص',
    ],

    'plan_limits' => [
        'max_hotels' => 'عدد الفنادق',
        'max_rooms_per_hotel' => 'عدد الغرف في الفندق',
    ],

    'import_outcomes' => [
        'imported' => 'مستوردة',
        'skipped' => 'متجاوزة',
        'duplicate' => 'مكررة',
        'invalid' => 'غير صالحة',
        'unresolved' => 'غير محسومة',
    ],
];
