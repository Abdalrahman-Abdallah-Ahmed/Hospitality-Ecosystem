<?php

/*
|--------------------------------------------------------------------------
| Imports of rooms, activities and sales (spec 055)
|--------------------------------------------------------------------------
|
| Limits, and the headings other systems use for each field, as
| SheetReader::normalizeHeader() returns them (lower case, punctuation folded
| to "_", Arabic folded by ArabicText). A field's own name and its label in
| each language are known without being listed. Files are kept on the
| reservation import's private disk.
*/

return [

    'max_rows' => 5000,

    // The header row is chosen among the first of these.
    'header_rows' => 10,

    // Rows of each sheet kept for the matching screen, and how many sheets.
    'head_rows' => 30,
    'max_sheets' => 20,

    'ttl_hours' => 24,

    'headings' => [
        'rooms' => [
            'room' => 'room_number', 'room_no' => 'room_number', 'room_num' => 'room_number', 'rm' => 'room_number',
            'rm_no' => 'room_number', 'number' => 'room_number', 'no' => 'room_number', 'unit' => 'room_number', 'unit_no' => 'room_number',
            'type' => 'room_type', 'room_category' => 'room_type', 'category' => 'room_type', 'room_type_name' => 'room_type',
            'flr' => 'floor', 'floor_no' => 'floor', 'floor_number' => 'floor', 'level' => 'floor',
            'wing' => 'building', 'block' => 'building', 'tower' => 'building', 'building_name' => 'building',
            'الغرفه' => 'room_number', 'الغرفة' => 'room_number', 'غرفة' => 'room_number', 'النوع' => 'room_type', 'فئة_الغرفة' => 'room_type',
            'الدور' => 'floor', 'طابق' => 'floor', 'مبني' => 'building', 'الجناح' => 'building',
        ],

        'activities' => [
            'activity' => 'name', 'title' => 'name', 'service' => 'name', 'excursion' => 'name',
            'rate' => 'price', 'cost' => 'price', 'amount' => 'price', 'price_per_person' => 'price', 'unit_price' => 'price',
            'type' => 'category', 'activity_category' => 'category', 'group' => 'category',
            'details' => 'description', 'notes' => 'description', 'about' => 'description',
            'priced_per' => 'price_basis', 'price_type' => 'price_basis', 'pricing' => 'price_basis',
            'status' => 'is_active', 'enabled' => 'is_active',
            'from' => 'available_from', 'start_date' => 'available_from', 'season_start' => 'available_from',
            'to' => 'available_until', 'until' => 'available_until', 'end_date' => 'available_until', 'season_end' => 'available_until',
            'suitable_for' => 'audience', 'for' => 'audience',
            'duration' => 'duration_days', 'days' => 'duration_days',
            'capacity' => 'daily_capacity', 'max_per_day' => 'daily_capacity', 'daily_limit' => 'daily_capacity',
            'النشاط' => 'name', 'الاسم' => 'name', 'التصنيف' => 'category',
            'المدة' => 'duration_days', 'السعة' => 'daily_capacity', 'من' => 'available_from', 'الي' => 'available_until',
        ],

        'sales' => [
            'receipt' => 'receipt_number', 'receipt_no' => 'receipt_number', 'check' => 'receipt_number', 'check_no' => 'receipt_number',
            'check_number' => 'receipt_number', 'bill_no' => 'receipt_number', 'invoice_no' => 'receipt_number', 'invoice_number' => 'receipt_number',
            'ticket_no' => 'receipt_number', 'order_no' => 'receipt_number',
            'description' => 'item', 'item_name' => 'item', 'product' => 'item',
            'department' => 'category', 'outlet' => 'category', 'type' => 'category',
            'total' => 'amount', 'total_amount' => 'amount', 'net_amount' => 'amount', 'paid' => 'amount', 'value' => 'amount',
            'closed_at' => 'time', 'sold_at' => 'time', 'date_time' => 'time', 'datetime' => 'time', 'timestamp' => 'time',
            'sale_date' => 'date', 'business_date' => 'date', 'closed_time' => 'clock_time', 'sale_time' => 'clock_time',
            'curr' => 'currency', 'room' => 'room_number', 'room_no' => 'room_number', 'rm' => 'room_number',
            'booking' => 'booking_code', 'booking_reference' => 'booking_code', 'booking_ref' => 'booking_code',
            'الايصال' => 'receipt_number', 'الصنف' => 'item', 'الاجمالي' => 'amount', 'وقت_البيع' => 'time', 'التاريخ' => 'date', 'الوقت' => 'clock_time', 'الغرفة' => 'room_number',
        ],
    ],
];
