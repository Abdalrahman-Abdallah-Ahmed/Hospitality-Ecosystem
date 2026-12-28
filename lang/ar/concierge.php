<?php

/*
| Fixed guest replies of the AI concierge (spec 039), Arabic. Sent without an
| AI call, so they cost no credits. The same keys as lang/en/concierge.php.
*/

return [
    'cap_holding_reply' => 'شكرًا لرسالتك. سيرد عليك أحد أعضاء فريقنا قريبًا.',
    'after_hours_reply' => 'فريقنا متاح مجددًا ابتداءً من :start. لقد أحلنا طلبك وسنتابع معك حينها.',

    // Also sent to staff who use the advisor on WhatsApp.
    'failed_reply' => 'عذرًا، حدث خطأ من جهتنا ولم أتمكن من الرد. يرجى المحاولة بعد قليل، أو التواصل مع الفندق مباشرة.',
    'not_paired_reply' => 'هذا الرقم غير مرتبط بحسابك بعد. يرجى ربط جهاز واتساب من لوحة التحكم قبل استخدام المستشار الذكي هنا.',
];
