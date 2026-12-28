<?php

namespace App\Support\Audit;

use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\AiInsights;
use App\Models\Booking;
use App\Models\CreditRateSet;
use App\Models\ExchangeRate;
use App\Models\Guest;
use App\Models\GuestMemory;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\HotelPolicy;
use App\Models\HotelSetup;
use App\Models\KnowledgeBaseArticle;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeIndexRebuild;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\ProactiveMessage;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Sale;
use App\Models\StaffRole;
use App\Models\Stay;
use App\Models\Subscription;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Models\TopupPack;
use App\Models\User;
use App\Models\VoucherEmailRequest;
use App\Models\VoucherTemplate;

/**
 * The record types whose history can be read at /api/history/{type}/{id},
 * keyed by URL slug. Shared by HistoryController and the AI activity list,
 * which links each entry's target to its history (SPEC-083 FR-034).
 */
class HistorySubjects
{
    /**
     * Readable at /api/history/{slug}/{id}.
     *
     * @var array<string, class-string>
     */
    public const READABLE = [
        'reservation' => Reservation::class,
        'sale' => Sale::class,
        'stay' => Stay::class,
        'guest' => Guest::class,
        'recommendation' => Recommendation::class,
        'task' => Task::class,
        'ai-insights' => AiInsights::class,
        'activity' => Activity::class,
        'knowledge-base-article' => KnowledgeBaseArticle::class,
        'booking' => Booking::class,
        'room' => Room::class,
        'room-type' => RoomType::class,
        'guest-memory' => GuestMemory::class,
    ];

    /**
     * Named in the activity log, but with no history of their own.
     *
     * @var array<string, class-string>
     */
    private const NAMED_ONLY = [
        'proactive-message' => ProactiveMessage::class,
        'user' => User::class,
        'team' => Team::class,
        'hotel' => Hotel::class,
        'hotel-account' => HotelGroup::class,
        'task-category' => TaskCategory::class,
        'activity-category' => ActivityCategory::class,
        'hotel-policy' => HotelPolicy::class,
        'staff-role' => StaffRole::class,
        'knowledge-document' => KnowledgeDocument::class,
        'knowledge-rebuild' => KnowledgeIndexRebuild::class,
        'voucher-template' => VoucherTemplate::class,
        'voucher-email-request' => VoucherEmailRequest::class,
        'reservation-guest' => ReservationGuest::class,
        'reservation-room' => ReservationRoom::class,
        'recommendation-outcome' => RecommendationOutcome::class,
        'hotel-setup' => HotelSetup::class,
    ];

    /**
     * Named only by platform events (spec 054). Apart from the lists above, so
     * a hotel's log never offers a plan or an order as a filter.
     *
     * @var array<string, class-string>
     */
    private const PLATFORM_ONLY = [
        'plan' => Plan::class,
        'plan-version' => PlanVersion::class,
        'subscription' => Subscription::class,
        'order' => Order::class,
        'credit-rate-set' => CreditRateSet::class,
        'topup-pack' => TopupPack::class,
        'exchange-rate' => ExchangeRate::class,
    ];

    /**
     * @return class-string|null
     */
    public static function classFor(string $slug): ?string
    {
        return self::READABLE[$slug] ?? self::NAMED_ONLY[$slug] ?? self::PLATFORM_ONLY[$slug] ?? null;
    }

    /**
     * The slug for a stored morph type (the class name), or null.
     */
    public static function slugFor(?string $morphType): ?string
    {
        if ($morphType === null) {
            return null;
        }

        $slug = array_search($morphType, [...self::READABLE, ...self::NAMED_ONLY, ...self::PLATFORM_ONLY], true);

        return $slug === false ? null : $slug;
    }

    /**
     * Every slug an AI activity entry can name as its target.
     *
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys([...self::READABLE, ...self::NAMED_ONLY]);
    }

    /**
     * Every slug a platform event can name.
     *
     * @return list<string>
     */
    public static function platformSlugs(): array
    {
        return ['hotel-account', 'hotel', 'user', ...array_keys(self::PLATFORM_ONLY)];
    }

    public static function hasHistory(string $slug): bool
    {
        return isset(self::READABLE[$slug]);
    }
}
