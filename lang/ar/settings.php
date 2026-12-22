<?php

/*
| The settings module (spec 039), Arabic. The same keys as
| lang/en/settings.php (constitution: English and Arabic).
*/

return [
    'sections' => [
        'general' => ['label' => 'عام'],
        'operations' => ['label' => 'التشغيل'],
        'ai_concierge' => ['label' => 'الكونسيرج الذكي'],
        'bookings' => ['label' => 'الحجوزات'],
        'invoice' => ['label' => 'الفواتير'],
        'vouchers' => ['label' => 'القسائم'],
        'notifications' => ['label' => 'الإشعارات'],
        'credit_budget' => ['label' => 'ميزانية الرصيد'],
        'security' => ['label' => 'الأمان'],
    ],

    'errors' => [
        'moved_field' => 'انتقل :field إلى إعدادات :section.',
        'mandatory_kind' => 'هذا الإشعار إلزامي ولا يمكن إيقافه.',
        'unknown_field' => 'إعداد غير معروف [:field].',
        'reset_hotel_only' => ':field خاص بهذا الفندق ولا يمكن إعادته إلى قيمة الحساب.',
        'set_and_reset' => 'لا يمكن تعيين :field وإعادة ضبطه في الطلب نفسه.',
        'server_only' => 'يُضبط :field برفع ملف، لا عبر تعديل الإعدادات.',
        'two_factor_failed' => 'الرمز غير صحيح أو انتهت صلاحية تسجيل الدخول. سجّل الدخول مجددًا.',
        'two_factor_enrollment_required' => 'فعّل تسجيل الدخول بخطوتين للمتابعة.',
        'two_factor_reset_self' => 'لإيقاف تسجيل الدخول بخطوتين لحسابك، استخدم إعدادات الأمان وأكّد كلمة المرور.',
    ],
];
