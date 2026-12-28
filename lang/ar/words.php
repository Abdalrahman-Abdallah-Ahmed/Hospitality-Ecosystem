<?php

/*
| Words the backend puts inside its own sentences (spec 053), Arabic. The same
| keys as lang/en/words.php.
*/

return [
    'or' => ' أو ',
    'and' => ' و',
    'comma' => '، ',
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

    // Where a reservation import stopped.
    'import_stage' => [
        'start' => 'البداية',
        'parse' => 'قراءة الملف',
        'normalize' => 'قراءة القيم',
        'validate' => 'التحقق',
        'map' => 'تجميع الحجوزات',
        'import' => 'الحفظ',
        'report' => 'التقرير',
    ],

    // What an import sentence names besides its fields (ImportFields).
    'import_parts' => [
        'guest' => 'النزيل',
        'rooms' => 'الغرف',
        'primary guest' => 'النزيل الرئيسي',
    ],

    // The headings of the sales template. A file may use either language.
    'sale_import_columns' => [
        'receipt_number' => 'رقم الإيصال',
        'item' => 'البند',
        'category' => 'الفئة',
        'amount' => 'المبلغ',
        'time' => 'وقت البيع',
        'currency' => 'العملة',
        'room_number' => 'رقم الغرفة',
        'booking_code' => 'رمز حجز النشاط',
    ],

    // The state of a guest memory extraction.
    'guest_memory_extraction_status' => [
        'running' => 'قيد التنفيذ',
        'pending_retry' => 'بانتظار إعادة المحاولة',
        'extracted' => 'مكتمل',
        'skipped_no_messages' => 'متجاوز لعدم وجود رسائل',
        'skipped_disabled' => 'متجاوز لأن ذاكرة النزلاء متوقفة',
        'skipped_spend_ceiling' => 'متجاوز لبلوغ حد الإنفاق',
        'skipped_subscription_inactive' => 'متجاوز لأن الاشتراك غير نشط',
        'skipped_credits_exhausted' => 'متجاوز لنفاد الرصيد',
        'failed' => 'فاشل',
    ],

    // The headings of the reservation import's report.
    'import_report_columns' => [
        'row_number' => 'رقم الصف',
        'external_reference' => 'رقم الحجز',
        'outcome' => 'النتيجة',
        'fields' => 'الحقول',
        'reason' => 'السبب',
        'warning' => 'التحذير',
    ],

    'import_decimal_mark' => ['dot' => 'النقطة', 'comma' => 'الفاصلة'],
];
