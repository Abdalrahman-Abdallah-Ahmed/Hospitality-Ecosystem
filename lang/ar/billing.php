<?php

// Only the guest-facing reply is translated (spec 035, R7). Staff-facing
// billing messages are English only until a staff locale exists.
return [
    'credits_exhausted_guest_reply' => 'شكرًا لرسالتك. سيرد عليك أحد أعضاء فريقنا قريبًا.',

    // Spec 039.
    'hotel_credit_limit' => 'استخدم هذا الفندق حد رصيده الشهري للذكاء الاصطناعي. يمكن لمالك الحساب رفعه.',
    'credits_threshold_title' => 'تم استخدام :percent% من رصيد الذكاء الاصطناعي',
    'credits_threshold_body' => 'استخدم حسابك :percent% من رصيد الذكاء الاصطناعي المتاح في هذه الفترة. يمكن للمالك شراء رصيد إضافي أو تغيير الخطة لتجنب أي انقطاع.',

    // Spec 044: the Free plan.
    'standing_moved_to_free_title' => 'أصبح حسابك على الخطة المجانية',
    'standing_moved_to_free_body' => 'يمكنك متابعة إدارة فندقك كما كنت: الغرف والحجوزات وتسجيل الوصول والتدبير المنزلي والمهام تعمل كلها. يواصل المساعد الذكي الرد على النزلاء برصيد شهري صغير، أما المستشار الذكي والتحليلات والتوصيات والرسائل الاستباقية فليست ضمن الخطة. اختر خطة مدفوعة في أي وقت لإعادة تشغيل كل شيء.',
    'not_in_plan' => 'هذه الميزة غير مشمولة في خطتك. اختر خطة مدفوعة لاستخدامها.',
    'not_in_plan_whatsapp_reply' => 'المساعد الذكي غير مشمول في خطتك. اختر خطة مدفوعة من لوحة التحكم لاستخدامه.',
    'plan_limit_hotels' => 'تسمح الخطة بحد أقصى :max فندق. اختر خطة تسمح بفنادق أكثر.',
    'plan_limit_rooms' => 'تسمح الخطة بحد أقصى :max غرفة في كل فندق، ويضم فندق «:hotel» :current غرفة. اختر خطة تتيح غرفًا أكثر لكل فندق.',
    'free_starts_after_trial' => 'تبدأ الخطة المجانية تلقائيًا عند انتهاء الفترة التجريبية. اختر خطة مدفوعة للاحتفاظ بكل الميزات.',
    'moves_to_free' => 'سينتقل حسابك إلى الخطة المجانية في نهاية الفترة المدفوعة.',
    // Spec 045: a plan the account has outgrown. The unnamed sentence goes to
    // recipients who cannot open the hotel it is about.
    'standing_change_dropped_title' => 'أُلغي تغيير الخطة الذي جدولته',
    'standing_change_dropped_body_hotels' => 'جدولتَ خطة :plan التي تسمح بحد أقصى :max فندق، لكن عدد فنادق حسابك أصبح :current. يبقى حسابك على خطته الحالية ويتجدد بسعرها الحالي.',
    'standing_change_dropped_body_rooms' => 'جدولتَ خطة :plan التي تسمح بحد أقصى :max غرفة في كل فندق، لكن فندق «:hotel» أصبح فيه :current غرفة. يبقى حسابك على خطته الحالية ويتجدد بسعرها الحالي.',
    'standing_change_dropped_body_rooms_unnamed' => 'جدولتَ خطة :plan التي تسمح بحد أقصى :max غرفة في كل فندق، لكن أحد فنادقك أصبح فيه عدد أكبر. يبقى حسابك على خطته الحالية ويتجدد بسعرها الحالي.',
    'standing_free_not_fitting_title' => 'حسابك للقراءة فقط',
    'standing_free_not_fitting_body_hotels' => 'انتهى اشتراكك، وتسمح الخطة المجانية بحد أقصى :max فندق، بينما يضم حسابك :current. يبقى حسابك للقراءة فقط إلى أن تختار خطة مناسبة.',
    'standing_free_not_fitting_body_rooms' => 'انتهى اشتراكك، وتسمح الخطة المجانية بحد أقصى :max غرفة في كل فندق، بينما يضم فندق «:hotel» :current غرفة. يبقى حسابك للقراءة فقط إلى أن تختار خطة مناسبة.',
    'standing_free_not_fitting_body_rooms_unnamed' => 'انتهى اشتراكك، وتسمح الخطة المجانية بحد أقصى :max غرفة في كل فندق، بينما يضم أحد فنادقك عددًا أكبر. يبقى حسابك للقراءة فقط إلى أن تختار خطة مناسبة.',
    'custom_price_on_free' => 'لا يمكن تحديد سعر لحساب على الخطة المجانية لأنه لا يُحاسَب أبدًا. عيّن خطة مدفوعة أولًا.',
];
