<?php

namespace App\Enums;

use App\Models\CreditRateSet;
use Carbon\CarbonImmutable;

/**
 * Everything the system counts. WP-6's features catalogue is deferred, so
 * this enum is the catalogue for now — a fixed list in code rather than a
 * table, because nothing yet needs to add a feature without a deploy.
 *
 * Three categories, one table. They answer different questions and are easy
 * to confuse:
 *
 *  - Cost drivers   — what we pay for. Summed from events.
 *  - Value signals  — what the customer gets. Summed from events.
 *  - Scale          — what exists right now. Recounted, never summed.
 *
 * Feature codes are permanent. Once a code has been written to meter_events
 * it must never be renamed, or the history stops adding up.
 */
enum MeterFeature: string
{
    // Cost drivers.
    case AI_MESSAGES = 'ai_messages';
    case AI_INSIGHTS_GENERATED = 'ai_insights_generated';
    case RECOMMENDATIONS_GENERATED = 'recommendations_generated';
    case EMBEDDINGS_GENERATED = 'embeddings_generated';
    case KNOWLEDGE_PAGES_READ = 'knowledge_pages_read';
    case GUEST_MEMORY_EXTRACTIONS = 'guest_memory_extractions';

    // Value signals.
    case RECOMMENDATIONS_DELIVERED = 'recommendations_delivered';
    case BOOKINGS_CREATED = 'bookings_created';
    case BOOKINGS_REALISED = 'bookings_realised';
    case CONVERSATIONS_HANDLED = 'conversations_handled';
    // Stored codes are permanent, so the code keeps the name sales had before
    // spec 049; label() says what it counts now.
    case SALE_ROWS_IMPORTED = 'transaction_rows_imported';
    case PROACTIVE_MESSAGES_SENT = 'proactive_messages_sent';

    // Scale.
    // `properties` is the hospitality word for what this system calls a
    // hotel, and it counts rows in the `hotels` table — nothing else. The
    // code cannot be renamed: it is written into meter_events and the history
    // stops adding up if it changes. label() says "Hotels" instead, which is
    // the half that may be reworded freely because nothing is keyed on it.
    case PROPERTIES = 'properties';
    case USERS = 'users';
    case GUESTS = 'guests';
    case STAYS = 'stays';
    // Rooms per account, metered only: a plan has one price and limits rooms per hotel (spec 045).
    case ROOMS = 'rooms';

    public function unit(): string
    {
        return match ($this) {
            self::AI_MESSAGES => 'messages',
            self::AI_INSIGHTS_GENERATED => 'insights',
            self::RECOMMENDATIONS_GENERATED, self::RECOMMENDATIONS_DELIVERED => 'recommendations',
            self::EMBEDDINGS_GENERATED => 'chunks',
            self::KNOWLEDGE_PAGES_READ => 'pages',
            self::GUEST_MEMORY_EXTRACTIONS => 'extractions',
            self::BOOKINGS_CREATED, self::BOOKINGS_REALISED => 'bookings',
            self::CONVERSATIONS_HANDLED => 'conversations',
            self::SALE_ROWS_IMPORTED => 'rows',
            self::PROACTIVE_MESSAGES_SENT => 'messages',
            self::PROPERTIES => 'hotels',
            self::USERS => 'users',
            self::GUESTS => 'guests',
            self::STAYS => 'stays',
            self::ROOMS => 'rooms',
        };
    }

    /**
     * Which of the three kinds of thing this counts. They share one table but
     * answer different questions, and a report that mixes them is describing
     * nothing in particular:
     *
     *  - cost_driver  — what we pay for
     *  - value_signal — what the customer gets
     *  - seat         — what exists right now
     */
    public function category(): string
    {
        return match ($this) {
            self::AI_MESSAGES,
            self::AI_INSIGHTS_GENERATED,
            self::RECOMMENDATIONS_GENERATED,
            self::EMBEDDINGS_GENERATED,
            self::KNOWLEDGE_PAGES_READ,
            self::GUEST_MEMORY_EXTRACTIONS => 'cost_driver',

            self::RECOMMENDATIONS_DELIVERED,
            self::BOOKINGS_CREATED,
            self::BOOKINGS_REALISED,
            self::CONVERSATIONS_HANDLED,
            self::SALE_ROWS_IMPORTED,
            self::PROACTIVE_MESSAGES_SENT => 'value_signal',

            self::PROPERTIES, self::USERS, self::GUESTS, self::STAYS, self::ROOMS => 'seat',
        };
    }

    /**
     * The name this feature is published under in an API response.
     *
     * Almost always the code itself. The exception is `properties`, which is
     * the hospitality word for a hotel and reads as real estate to everyone
     * else — it is published as `hotels`.
     *
     * The stored code does NOT change and cannot: it is written into
     * meter_events, and renaming it would orphan every row already recorded.
     * So the two names are carried together — this one as the key, the
     * permanent one alongside it as `code` — and anyone correlating a
     * response against the database can still see which meter a figure came
     * from. A rename that hides its own provenance is how a reporting layer
     * stops being reconcilable.
     */
    public function publicCode(): string
    {
        return match ($this) {
            self::PROPERTIES => 'hotels',
            default => $this->value,
        };
    }

    /**
     * A short, non-technical name for a customer-facing screen. Feature codes
     * are permanent and therefore ugly; this is the part that may be reworded
     * freely, because nothing is keyed on it.
     */
    public function label(): string
    {
        return match ($this) {
            self::AI_MESSAGES => 'AI messages',
            self::AI_INSIGHTS_GENERATED => 'AI insights',
            self::RECOMMENDATIONS_GENERATED => 'Recommendations generated',
            self::RECOMMENDATIONS_DELIVERED => 'Recommendations delivered',
            self::EMBEDDINGS_GENERATED => 'Knowledge base indexing',
            self::KNOWLEDGE_PAGES_READ => 'Knowledge pages read by AI',
            self::GUEST_MEMORY_EXTRACTIONS => 'Guest memory extractions',
            self::BOOKINGS_CREATED => 'Bookings created',
            self::BOOKINGS_REALISED => 'Bookings realised',
            self::CONVERSATIONS_HANDLED => 'Conversations handled',
            self::SALE_ROWS_IMPORTED => 'Sale rows imported',
            self::PROACTIVE_MESSAGES_SENT => 'Proactive messages sent',
            self::PROPERTIES => 'Hotels',
            self::USERS => 'Users',
            self::GUESTS => 'Guests',
            self::STAYS => 'Stays',
            self::ROOMS => 'Rooms',
        };
    }

    /**
     * The day a feature added after metering began started being measured;
     * null for every feature measured from the start.
     *
     * Events before this date were never recorded and are not backfilled, so
     * a report covering earlier days must say so rather than show a zero
     * that reads as no activity. The date is fixed here, next to the feature,
     * not derived from the first event — which would move if nobody used the
     * feature in its first weeks.
     */
    public function measuredSince(): ?CarbonImmutable
    {
        return match ($this) {
            // The day this feature started being measured; events before it
            // were never recorded.
            self::GUEST_MEMORY_EXTRACTIONS => CarbonImmutable::parse('2026-10-11'),
            default => null,
        };
    }

    /**
     * Knowledge processing: what a hotel's onboarding allowance pays for (D27).
     */
    public function isKnowledgeWork(): bool
    {
        return $this === self::EMBEDDINGS_GENERATED || $this === self::KNOWLEDGE_PAGES_READ;
    }

    /**
     * The credit-rate key an event of this feature is debited at (spec 035),
     * or null when it costs no credits. Every cost driver is priced under its
     * own code; a proactive message is a hotel-started WhatsApp send (D23).
     */
    public function creditRateKey(): ?string
    {
        return match (true) {
            $this->category() === 'cost_driver' => $this->value,
            $this === self::PROACTIVE_MESSAGES_SENT => CreditRateSet::WHATSAPP_OUTBOUND,
            default => null,
        };
    }

    /**
     * A seat is "how many exist right now", read back from its own table. It
     * is never incremented: incrementing produces a property count that only
     * ever rises, surviving every hotel anyone deletes.
     */
    public function isSeat(): bool
    {
        return in_array($this, self::seats(), true);
    }

    /**
     * @return array<int, self>
     */
    public static function seats(): array
    {
        return [self::PROPERTIES, self::USERS, self::GUESTS, self::STAYS, self::ROOMS];
    }

    /**
     * Features that have no source to record from yet, and so are declared
     * but never written. Named here rather than omitted so the reporting
     * endpoint can return an explicit gap instead of a silent zero — a
     * missing meter and a meter reading zero are different facts.
     *
     *  - CONVERSATIONS_HANDLED needs a definition of when a conversation
     *    ends. agent_conversations has no status column and the
     *    ConversationStatus enum is unused, so there is no such moment yet.
     *
     * RECOMMENDATIONS_DELIVERED used to be listed here, because delivery was
     * assumed rather than measured. It is now recorded once per
     * recommendation by RecommendationDeliveryService, when the stamp on
     * recommendations.delivered_at is first written — a measurement, never
     * an assumption.
     *
     * @return array<int, self>
     */
    public static function awaitingSource(): array
    {
        return [self::CONVERSATIONS_HANDLED];
    }

    public function isAwaitingSource(): bool
    {
        return in_array($this, self::awaitingSource(), true);
    }
}
