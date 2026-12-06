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
];
