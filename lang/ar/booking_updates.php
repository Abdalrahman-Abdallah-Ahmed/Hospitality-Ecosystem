<?php

/*
 * Arabic booking updates (spec 048). The same keys as
 * lang/en/booking_updates.php (constitution: English and Arabic).
 */
return [

    'confirmed' => 'مرحباً :first_name، تم تأكيد حجزك في :hotel: :booking.',

    'declined' => 'مرحباً :first_name، نعتذر، لم يتمكن :hotel من تأكيد حجزك: :booking.',

    'moved' => 'مرحباً :first_name، تم تغيير حجزك في :hotel. أصبح الآن: :booking.',

    'cancelled' => 'مرحباً :first_name، تم إلغاء حجزك في :hotel: :booking.',

    'cancelled_on_request' => 'مرحباً :first_name، تم إلغاء حجزك في :hotel بناءً على طلبك: :booking.',

    'reservation_ended' => 'مرحباً :first_name، نظراً لانتهاء إقامتك المحجوزة في :hotel، تم إلغاء حجوزات الأنشطة التالية:',

    'cancellation_declined' => 'مرحباً :first_name، حجزك في :hotel لا يزال قائماً: :booking.',

    'still_waiting' => 'لم يتم تأكيده بعد. سنخبرك بالنتيجة.',

    'subjects' => [
        'confirmed' => ':hotel: تم تأكيد حجزك :reference',
        'declined' => ':hotel: لم نتمكن من تأكيد حجزك :reference',
        'moved' => ':hotel: تم تغيير حجزك :reference',
        'cancelled' => ':hotel: تم إلغاء حجزك :reference',
        'cancelled_on_request' => ':hotel: تم إلغاء حجزك :reference',
        'reservation_ended' => ':hotel: تم إلغاء حجوزات أنشطتك',
        'cancellation_declined' => ':hotel: حجزك :reference لا يزال قائماً',
    ],

    'on_date' => 'بتاريخ :date',
    'at_time' => 'الساعة :time',
    'reference' => '(رقم المرجع :reference)',

    // When the guest's first name is not known.
    'guest' => 'ضيفنا',

];
