<?php

/*
| What the system writes on records the whole team reads (spec 053, FR-030),
| Arabic. The same keys as lang/en/system_tasks.php.
*/

return [
    'cleaning' => [
        'check_out' => 'تنظيف الغرفة :room بعد تسجيل المغادرة',
        'stay_over' => 'تنظيف الغرفة :room أثناء الإقامة',
        're_clean' => 'إعادة تنظيف الغرفة :room',
        'return_to_service' => 'تنظيف الغرفة :room بعد الإصلاح',
        'manual' => 'تنظيف الغرفة :room',
    ],

    'inspection' => 'فحص الغرفة :room',
    'failed_inspection' => 'لم تجتز الفحص: :note',

    'maintenance' => 'الغرفة :room: :issue',

    'cancellation_request' => 'طلب إلغاء: :item بتاريخ :date (:reference)',
    'no_date' => 'غير محدد',
    'cancelled_on_request' => 'أُلغي بناءً على طلب النزيل.',

    'escalation' => 'نزيل يحتاج إلى مساعدة موظف',
    'no_credits' => 'نفد رصيد الذكاء الاصطناعي للحساب، فلم يتمكن المساعد الذكي من الرد. كتب النزيل: :message',
    'daily_cap' => 'بلغ الفندق الحد اليومي لرسائل الذكاء الاصطناعي، فلم يرد المساعد الذكي. كتب النزيل: :message',
    'credit_limit' => 'بلغ الفندق الحد الشهري لرصيد الذكاء الاصطناعي، فلم يرد المساعد الذكي. كتب النزيل: :message',

    'unanswered' => 'لم يتمكن المساعد الذكي من الرد على آخر رسالة للنزيل؛ يرجى المتابعة.',

    // Task::memoryRequest() recognises saved titles by these words: do not reword them.
    'memory_request' => [
        'forget_memory' => 'طلب بخصوص الذاكرة — نسيان',
        'see_memories' => 'طلب بخصوص الذاكرة — الاطلاع عليها',
    ],

    'room_change' => 'طلب تغيير الغرفة',
    'room_change_from' => 'طلب تغيير الغرفة (الغرفة :room)',
    'room_preference' => 'التفضيل: :preference',

    'booking_ended' => [
        'reservation_cancelled' => 'أُلغي الحجز :code.',
        'reservation_no_show' => 'سُجّل الحجز :code كعدم حضور.',
        'early_check_out' => 'غادر نزيل الحجز :code مبكرًا.',
        'reservation_deleted' => 'حُذف الحجز :code.',
    ],

    'reservation_payment' => 'الحجز :code',

    'room_type_description' => 'أُنشئ تلقائيًا؛ راجع السعة والسعر.',

    'imported_cancelled' => 'استُورد مع حجز ملغى أو سُجّل كعدم حضور.',
];
