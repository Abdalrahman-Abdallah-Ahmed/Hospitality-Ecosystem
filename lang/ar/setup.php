<?php

/*
| The starter content a setup preset creates (spec 053, FR-023), Arabic. The
| same keys as lang/en/setup.php.
*/

return [
    'room_type' => [
        'single' => ['name' => 'غرفة فردية', 'description' => 'غرفة لنزيل واحد.'],
        'double' => ['name' => 'غرفة مزدوجة', 'description' => 'غرفة لشخصين بسرير مزدوج.'],
        'twin' => ['name' => 'غرفة بسريرين', 'description' => 'غرفة لشخصين بسريرين فرديين.'],
        'family' => ['name' => 'غرفة عائلية', 'description' => 'غرفة لبالغين اثنين وطفلين.'],
        'standard_single' => ['name' => 'غرفة فردية قياسية', 'description' => 'غرفة قياسية لنزيل واحد.'],
        'standard_double' => ['name' => 'غرفة مزدوجة قياسية', 'description' => 'غرفة قياسية لشخصين بسرير كوين.'],
        'deluxe' => ['name' => 'غرفة ديلوكس', 'description' => 'غرفة أوسع لشخصين بسرير كينج.'],
        'junior_suite' => ['name' => 'جناح جونيور', 'description' => 'جناح لبالغين اثنين وطفل واحد.'],
        'deluxe_room' => ['name' => 'غرفة ديلوكس', 'description' => 'غرفة لبالغين اثنين وطفل واحد بسرير كينج.'],
        'family_room' => ['name' => 'غرفة عائلية', 'description' => 'غرفة لبالغين اثنين وطفلين.'],
        'suite' => ['name' => 'جناح', 'description' => 'جناح يتسع لأربعة نزلاء.'],
        'villa' => ['name' => 'فيلا', 'description' => 'فيلا تتسع لستة نزلاء.'],
        'dorm_mixed' => ['name' => 'سرير في غرفة مشتركة – مختلطة', 'description' => 'سرير واحد في غرفة نوم مشتركة مختلطة.'],
        'dorm_female' => ['name' => 'سرير في غرفة مشتركة – للنساء فقط', 'description' => 'سرير واحد في غرفة نوم مشتركة للنساء فقط.'],
        'private_double' => ['name' => 'غرفة خاصة مزدوجة', 'description' => 'غرفة خاصة لشخصين بسرير مزدوج.'],
        'private_twin' => ['name' => 'غرفة خاصة بسريرين', 'description' => 'غرفة خاصة لشخصين بسريرين فرديين.'],
        'studio' => ['name' => 'استوديو', 'description' => 'استوديو لشخصين بسرير كوين.'],
        'one_bedroom' => ['name' => 'شقة بغرفة نوم واحدة', 'description' => 'غرفة نوم واحدة لبالغين اثنين وطفل واحد.'],
        'two_bedroom' => ['name' => 'شقة بغرفتي نوم', 'description' => 'غرفتا نوم لأربعة بالغين وطفلين.'],
        'beach_hut' => ['name' => 'كوخ على الشاطئ', 'description' => 'كوخ بسيط لشخصين على الشاطئ، بحمامات مشتركة.'],
        'family_hut' => ['name' => 'كوخ عائلي', 'description' => 'كوخ لبالغين اثنين وطفلين، بحمامات مشتركة.'],
        'chalet' => ['name' => 'شاليه', 'description' => 'شاليه لبالغين اثنين وطفل واحد بحمام خاص.'],
        'bedouin_tent' => ['name' => 'خيمة بدوية', 'description' => 'خيمة كبيرة لمجموعة من ستة أشخاص كحد أقصى.'],
    ],

    // HotelOperationalDefaults gives every hotel the first two teams, with their
    // cleaning, inspection and maintenance categories.
    'team' => [
        'housekeeping' => ['name' => 'التدبير المنزلي', 'description' => 'تنظيف الغرف وفحصها.'],
        'maintenance' => ['name' => 'الصيانة', 'description' => 'الإصلاحات وأعمال الصيانة.'],
        'front_desk' => ['name' => 'الاستقبال', 'description' => 'الاستقبال وطلبات النزلاء.'],
        'front_office' => ['name' => 'المكتب الأمامي', 'description' => 'الاستقبال والكونسيرج وطلبات النزلاء.'],
        'guest_experience' => ['name' => 'تجربة النزلاء', 'description' => 'الأنشطة والرحلات وفعاليات النزلاء.'],
    ],

    'task_category' => [
        'housekeeping' => [
            'cleaning' => ['name' => 'التنظيف', 'description' => 'تنظيف غرفة.'],
            'inspection' => ['name' => 'الفحص', 'description' => 'فحص غرفة بعد تنظيفها.'],
            'laundry' => ['name' => 'الغسيل', 'description' => 'غسيل النزلاء والفندق.'],
            'turndown' => ['name' => 'التجهيز المسائي', 'description' => 'خدمة تجهيز الغرفة في المساء.'],
            'bed_change' => ['name' => 'تغيير السرير', 'description' => 'تغيير فرش السرير في الغرفة المشتركة بين النزلاء.'],
            'linen_change' => ['name' => 'تغيير البياضات', 'description' => 'بياضات ومناشف نظيفة.'],
            'shared_bathrooms' => ['name' => 'الحمامات المشتركة', 'description' => 'تنظيف الحمامات وأماكن الاستحمام المشتركة.'],
        ],
        'maintenance' => [
            'maintenance' => ['name' => 'الصيانة', 'description' => 'إصلاح شيء معطل.'],
            'preventive_maintenance' => ['name' => 'الصيانة الوقائية', 'description' => 'فحوصات وأعمال صيانة مخططة.'],
            'pool_and_grounds' => ['name' => 'المسبح والحدائق', 'description' => 'المسابح والحدائق والمناطق الخارجية.'],
            'appliance_check' => ['name' => 'فحص الأجهزة', 'description' => 'فحص المطبخ والأجهزة.'],
            'beach_and_grounds' => ['name' => 'الشاطئ والمناطق الخارجية', 'description' => 'الشاطئ والمظلات والمناطق الخارجية.'],
            'power_and_water' => ['name' => 'الكهرباء والمياه', 'description' => 'المولّد والألواح الشمسية وخزانات المياه.'],
        ],
        'front_desk' => [
            'guest_request' => ['name' => 'طلب نزيل', 'description' => 'شيء طلبه أحد النزلاء.'],
        ],
        'front_office' => [
            'guest_request' => ['name' => 'طلب نزيل', 'description' => 'شيء طلبه أحد النزلاء.'],
            'concierge' => ['name' => 'الكونسيرج', 'description' => 'حجز الأنشطة ومساعدة النزلاء.'],
        ],
        'guest_experience' => [
            'activity_setup' => ['name' => 'تجهيز نشاط', 'description' => 'تجهيز النشاط قبل موعده.'],
            'excursion' => ['name' => 'رحلة خارجية', 'description' => 'تنظيم رحلة خارج الفندق.'],
        ],
    ],

    'staff_role' => [
        'front_desk' => ['name' => 'موظف الاستقبال', 'description' => 'الحجوزات وتسجيل الوصول والمغادرة والنزلاء.'],
        'housekeeper' => ['name' => 'موظف التدبير المنزلي', 'description' => 'تنظيف الغرف وتحديث حالتها.'],
        'maintenance_technician' => ['name' => 'فني الصيانة', 'description' => 'الإصلاحات وإخراج الغرف من الخدمة.'],
        'supervisor' => ['name' => 'المشرف', 'description' => 'أعمال الاستقبال مع إدارة المهام والفرق.'],
        'guest_experience' => ['name' => 'موظف تجربة النزلاء', 'description' => 'الأنشطة وحجوزاتها والتوصيات.'],
    ],

    'activity_category' => [
        // `description_<preset>` replaces the description in that preset.
        'dining' => [
            'name' => 'المطاعم',
            'description' => 'الإفطار والوجبات والمشروبات.',
            'description_resort' => 'المطاعم والوجبات والمشروبات.',
            'description_camp' => 'مطعم المخيم والوجبات والمشروبات.',
        ],
        'local_tours' => ['name' => 'جولات محلية', 'description' => 'رحلات وجولات قريبة.'],
        'airport_transfer' => ['name' => 'التوصيل من المطار وإليه', 'description' => 'رحلات التوصيل بين الفندق والمطار.'],
        'city_tours' => ['name' => 'جولات في المدينة', 'description' => 'جولات في المدينة مع مرشد.'],
        'meeting_rooms' => ['name' => 'قاعات الاجتماعات', 'description' => 'قاعات للاجتماعات والفعاليات.'],
        'spa_and_wellness' => ['name' => 'السبا والعافية', 'description' => 'علاجات ومساج وعناية بالعافية.'],
        'water_sports' => ['name' => 'الرياضات المائية', 'description' => 'الغوص والسنوركلينج والقوارب.'],
        'excursions' => ['name' => 'الرحلات الخارجية', 'description' => 'رحلات خارج الفندق.'],
        'kids_club' => ['name' => 'نادي الأطفال', 'description' => 'أنشطة للأطفال.'],
        'fitness' => ['name' => 'اللياقة البدنية', 'description' => 'صالة رياضية وحصص تدريب.'],
        'walking_tours' => ['name' => 'جولات سيرًا على الأقدام', 'description' => 'جولات سيرًا في المدينة مع مرشد.'],
        'social_events' => ['name' => 'لقاءات اجتماعية', 'description' => 'لقاءات تجمع النزلاء.'],
        'pub_crawls' => ['name' => 'سهرات جماعية', 'description' => 'سهرات في الخارج مع نزلاء آخرين.'],
        'grocery_delivery' => ['name' => 'توصيل البقالة', 'description' => 'توصيل البقالة إلى الشقة.'],
        'snorkelling_and_diving' => ['name' => 'السنوركلينج والغوص', 'description' => 'رحلات الشعاب المرجانية والمعدات ومراكز الغوص.'],
        'desert_safaris' => ['name' => 'سفاري الصحراء', 'description' => 'رحلات بالجيب والجمال في الصحراء والأودية.'],
        'bedouin_evenings' => ['name' => 'أمسيات بدوية', 'description' => 'نار مخيم وعشاء بدوي ومشاهدة النجوم.'],
    ],
];
