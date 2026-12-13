<?php

namespace App\Ai\Tools\Admin;

/**
 * The groups the Admin Advisor's tools are offered in (spec 041,
 * contracts/advisor-tool-groups.md). A turn gets the core group and the
 * groups its request needs; each tool declares its groups in AdminToolset.
 */
enum ToolGroup: string
{
    case CORE = 'core';
    case RESERVATIONS_STAYS = 'reservations_stays';
    case ROOMS_HOUSEKEEPING = 'rooms_housekeeping';
    case TASKS_MAINTENANCE = 'tasks_maintenance';
    case ACTIVITIES_BOOKINGS = 'activities_bookings';
    case GUESTS = 'guests';
    case KNOWLEDGE = 'knowledge';
    case RECOMMENDATIONS = 'recommendations';
    case REPORTS_STAFF = 'reports_staff';

    /**
     * What the group covers, for the classifier that picks groups.
     */
    public function description(): string
    {
        return match ($this) {
            self::CORE => 'finding a guest or a reservation by name or code, and searching the knowledge base (always given)',
            self::RESERVATIONS_STAYS => 'reservations and stays: listing, creating, changing or cancelling reservations, availability, room types, arrivals, departures, in-house guests, room assignment and moves, check-in, check-out, no-shows',
            self::ROOMS_HOUSEKEEPING => 'rooms and housekeeping: the rooms list, the housekeeping board, cleaning status, out-of-order rooms and returning them to service, adding a room',
            self::TASKS_MAINTENANCE => 'tasks and maintenance: listing, creating or updating staff tasks, task categories, maintenance issues, reporting a problem in a room',
            self::ACTIVITIES_BOOKINGS => 'activities and activity bookings: the activities list, creating an activity, booking a guest onto one, changing or cancelling a booking, guests\' cancellation requests',
            self::GUESTS => 'creating a guest profile or changing a guest\'s details',
            self::KNOWLEDGE => 'saving or correcting one of the hotel\'s knowledge base articles',
            self::RECOMMENDATIONS => 'activity recommendations waiting for approval: listing them, approving or rejecting one',
            self::REPORTS_STAFF => 'reports (occupancy, revenue, AI usage and other figures; also any question about what the AI costs, which is answered with the usage report), the staff list and roles, the hotel\'s settings',
        };
    }

    /**
     * Examples in English and Arabic, for the classifier.
     *
     * @return list<string>
     */
    public function examples(): array
    {
        return match ($this) {
            self::CORE => [],
            self::RESERVATIONS_STAYS => ['Who is arriving tomorrow?', 'سجّل دخول أحمد'],
            self::ROOMS_HOUSEKEEPING => ['Mark room 204 as clean', 'ما هي الغرف المتسخة؟'],
            self::TASKS_MAINTENANCE => ['Create a task to fix the AC in 305', 'ما المهام المفتوحة اليوم؟'],
            self::ACTIVITIES_BOOKINGS => ['Book Omar on the snorkelling trip on Friday', 'ألغِ حجز الرحلة البحرية'],
            self::GUESTS => ['Update Lina\'s phone number', 'أضف ضيفًا جديدًا اسمه سامي'],
            self::KNOWLEDGE => ['Save this as our pool hours article: 8 am to 8 pm', 'صحّح مقال تسجيل الخروج المتأخر'],
            self::RECOMMENDATIONS => ['Approve the spa recommendation for room 101', 'ما التوصيات التي تنتظر الموافقة؟'],
            self::REPORTS_STAFF => ['What was occupancy last week?', 'How much did the AI cost us this month?', 'من هم الموظفون في قسم التدبير؟'],
        };
    }

    /**
     * The groups a classifier may name: every group but core, which every
     * turn gets anyway.
     *
     * @return list<self>
     */
    public static function choosable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $group) => $group !== self::CORE));
    }
}
