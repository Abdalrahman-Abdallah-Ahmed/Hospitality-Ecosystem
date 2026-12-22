<?php

/*
| Staff notices (spec 037), Arabic. The same keys as lang/en/notifications.php
| (constitution: English and Arabic). Used once a user language setting exists.
*/

return [
    'task_assigned_title' => 'مهمة جديدة: :title',
    'task_assigned_body' => 'أُسندت إليك مهمة في :hotel.',

    'task_ai_created_title' => 'أنشأ الذكاء الاصطناعي مهمة: :title',
    'task_ai_created_body' => 'أنشأ المساعد الذكي مهمة في :hotel.',

    'booking_cancellation_requested_title' => 'طلب إلغاء: :item (:reference)',
    'booking_cancellation_requested_body' => 'طلب ضيف إلغاء حجز في :hotel. يبقى الحجز كما هو حتى يرد أحد على الطلب.',

    'booking_approval_needed_title' => 'حجز بحاجة إلى موافقة: :item (:reference)',
    'booking_approval_needed_body' => 'حجز ضيف نشاطًا عبر المحادثة في :hotel. الأماكن محجوزة له، وينتظر أن يؤكده أحد أو يلغيه.',
    'booking_approval_reminder_title' => 'لا يزال بانتظار الرد: :item (:reference)',
    'booking_approval_reminder_body' => 'لم يُرد بعد على حجز ضيف في :hotel. يبقى كما هو حتى يؤكده أحد أو يلغيه.',
    'booking_concierge_confirmed_title' => 'حجز جديد: :item (:reference)',
    'booking_concierge_confirmed_body' => 'أكد المساعد الذكي حجز ضيف في :hotel. لا يلزم أي إجراء.',
    'concierge_booking_details' => 'الضيف: :guest. الموعد: :when. العدد: :pax.',
    'concierge_booking_no_date' => 'دون تاريخ',

    'reservation_whatsapp_created_title' => 'حجز جديد عبر واتساب :reference',
    'reservation_whatsapp_created_body' => 'أُنشئ حجز عبر واتساب في :hotel.',

    'task_routing_problem_title' => 'مهمة دون مسؤول في :hotel',
    'task_routing_problem_body_no_team' => 'المهمة التلقائية ":title" ليس لها فريق تذهب إليه، فلم يُبلَّغ بها أحد.',
    'task_routing_problem_body_no_members' => 'ذهبت المهمة التلقائية ":title" إلى فريق بلا أعضاء، فلم يُبلَّغ بها أحد.',

    'billing_trial_ending_title' => 'تنتهي فترتك التجريبية بعد :days أيام',
    'billing_trial_ending_title_one' => 'تنتهي فترتك التجريبية غدًا',
    'billing_trial_ending_body' => 'اختر باقة قبل ذلك ليستمر كل شيء دون انقطاع.',
    'billing_trial_ended_title' => 'انتهت فترتك التجريبية',
    'billing_trial_ended_body' => 'انتهت فترتك التجريبية المجانية، وأصبح حسابك للقراءة فقط. اختر باقة لمواصلة إنشاء الحجوزات وإعادة تشغيل المساعد الذكي.',
    'billing_trial_ending_free_body' => 'اختر خطة قبل ذلك للاحتفاظ بكل الميزات، وإلا سينتقل حسابك إلى الخطة المجانية: يستمر عمل فندقك، ويحصل المساعد الذكي على رصيد شهري صغير، ويتوقف المستشار الذكي والتحليلات والتوصيات.',

    'guest_escalated_title' => 'ضيف يحتاج إلى موظف',
    'guest_escalated_body' => 'طلب :guest مساعدة الموظفين في :hotel.',

    'guest_memory_request_title' => 'طلب بخصوص ذاكرة الضيف',
    'guest_memory_request_body_see' => 'طلب :guest الاطلاع على ما يتذكره :hotel عنه.',
    'guest_memory_request_body_forget' => 'طلب :guest من :hotel نسيان شيء يتذكره عنه.',

    'task_overdue_title' => 'مهمة متأخرة: :title',
    'task_overdue_body_assignee' => 'كان موعد مهمتك في :hotel :due وما زالت مفتوحة.',
    'task_overdue_body_supervisors' => 'كان موعد مهمة في :hotel :due وما زالت مفتوحة بعد ساعتين.',

    'import_failed_title' => 'فشل استيراد الحجوزات',
    'import_failed_body' => 'توقف استيرادك للملف :file في :hotel: :reason',

    'import_completed_title' => 'اكتمل استيراد الحجوزات',
    'import_completed_body' => 'اكتمل استيرادك للملف :file في :hotel. الصفوف حسب النتيجة: :counts.',

    'voucher_email_failed_title' => 'تعذر إرسال القسيمة: :reference',
    'voucher_email_failed_body' => 'تعذر توصيل بريد القسيمة للحجز :reference في :hotel.',

    'account_admin_changed_title' => 'تغيرت صلاحيات المشرفين',
    'account_admin_changed_body_promoted' => 'أصبح :user مشرفًا في حسابك.',
    'account_admin_changed_body_demoted' => 'لم يعد :user مشرفًا في حسابك.',
    'account_admin_changed_body_removed' => 'حُذف :user، وهو مشرف في حسابك.',
    'account_admin_changed_body_owner_changed' => 'تغير دور مالك الحساب لـ :user.',

    'knowledge_blocked_title' => 'لم تُفهرس وثيقة المعرفة',
    'knowledge_blocked_body' => 'لم تُفهرس ":name" في :hotel لأن الحساب نفد رصيده من أرصدة الذكاء الاصطناعي أو اشتراكه غير نشط.',

    'knowledge_failed_title' => 'فشلت وثيقة المعرفة',
    'knowledge_failed_body' => 'تعذرت فهرسة ":name" في :hotel. :reason',

    'insights_ready_title' => 'رؤى جديدة من الذكاء الاصطناعي',
    'insights_ready_body' => 'رؤى جديدة من الذكاء الاصطناعي جاهزة لـ :hotel.',

    'summary_arrivals_without_room_title' => 'وصول دون غرفة',
    'summary_arrivals_without_room_body' => 'حالات الوصول اليوم في :hotel دون غرفة مخصصة: :count.',

    'summary_proactive_skipped_title' => 'رسائل ضيوف لم تُرسل',
    'summary_proactive_skipped_body' => 'رسائل الضيوف المخطط لها في :hotel التي لم تُرسل أمس: :count.',

    'task_completed_title' => 'اكتملت مهمة: :title',
    'task_completed_body' => 'أكمل :user مهمة أنشأتها في :hotel.',

    'account_access_changed_title' => 'تغيرت صلاحياتك',
    'account_access_changed_body' => 'تغيرت صلاحياتك. لديك الآن دور :role.',
    'account_access_changed_body_default' => 'تغيرت صلاحياتك. لديك الآن صلاحيات الموظف الافتراضية.',
    'account_access_changed_body_permissions' => 'تغيرت صلاحيات دورك :role.',

    'billing_statement_title' => 'كشف حسابك الشهري',
    'billing_statement_body' => 'من :from إلى :to استخدم حسابك :used من أرصدة الذكاء الاصطناعي، واشترى :topups من الشحنات، وسجل :payments من المدفوعات.',

    'account_support_session_title' => 'بدأت جلسة دعم على حسابك',
    'account_support_session_body' => 'بدأ فريق دعم المنصة جلسة باسمك في :time. تستمر حتى 30 دقيقة، ويُسجَّل كل إجراء فيها.',

    // Spec 039: the AI concierge's daily message cap.
    'ai_cap_near_title' => 'الكونسيرج الذكي يقترب من حده اليومي',
    'ai_cap_near_body' => 'أرسل الكونسيرج الذكي في :hotel :used من أصل :cap رسالة اليوم.',
    'ai_cap_reached_title' => 'بلغ الكونسيرج الذكي حده اليومي',
    'ai_cap_reached_body' => 'أرسل الكونسيرج الذكي في :hotel رسائله الـ :cap لهذا اليوم. يُحال الضيوف الذين يراسلون الآن إلى الموظفين حتى الغد أو حتى رفع الحد.',

    // Spec 039: a hotel's monthly credit limit.
    'credit_limit_near_title' => 'يقترب :hotel من حد رصيده الشهري',
    'credit_limit_near_body' => 'استخدم :hotel :used من أصل :limit رصيدًا للذكاء الاصطناعي في هذه الفترة.',
    'credit_limit_reached_title' => 'بلغ :hotel حد رصيده الشهري',
    'credit_limit_reached_body' => 'استخدم :hotel رصيده البالغ :limit لهذه الفترة. توقف الذكاء الاصطناعي ويُحال الضيوف إلى الموظفين حتى الفترة التالية أو حتى يرفع المالك الحد.',

    // Spec 039: the mail greeting, in the recipient's language.
    'greeting' => 'مرحبًا :name،',

    // Spec 039: account security.
    'login_alert_title' => 'تسجيل دخول جديد إلى حسابك',
    'login_alert_body' => 'تم تسجيل الدخول إلى حسابك من جهاز جديد: :device، من عنوان IP :ip، في :time. إن لم تكن أنت، فغيّر كلمة المرور وسجّل الخروج من جلساتك الأخرى.',
    'unknown_device' => 'جهاز غير معروف',
    'two_factor_reset_title' => 'أُعيد ضبط تسجيل الدخول بخطوتين',
    'two_factor_reset_body' => 'أوقف :name تسجيل الدخول بخطوتين لحسابك. فعّله مجددًا من إعدادات الأمان.',
];
