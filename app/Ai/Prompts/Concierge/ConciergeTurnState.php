<?php

namespace App\Ai\Prompts\Concierge;

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\ConciergeTone;
use App\Enums\ProactiveMessageStatus;
use App\Models\GuestMemory;
use App\Models\ProactiveMessage;
use App\Models\Recommendation;
use App\Models\Reservation;
use App\Services\Bookings\BookingUpdates;
use App\Services\Guests\GuestMemoryService;
use App\Support\Localization\Locale;
use App\Support\Settings\HotelSettings;
use App\Support\Settings\SettingsSection;
use Throwable;

/**
 * What the Concierge's instruction sections may read about one turn
 * (spec 041, data-model.md), read once before the prompt is assembled.
 *
 * The optional parts are each read on their own: one that fails is
 * reported and left empty, so its section is left out and the guest still
 * gets an answer. The always-on sections read nothing from here.
 */
final readonly class ConciergeTurnState
{
    /**
     * @param  list<string>|null  $persona  the hotel's persona lines; null when the hotel set nothing
     * @param  array{name: string, reason: ?string}|null  $pitchOffer  the one activity this turn may suggest
     * @param  list<string>  $proactiveMessages  the messages the hotel sent first in the last 24 hours, one line each
     * @param  list<string>  $memories  the guest notes, one fenced line each
     * @param  list<string>  $offeredTools  the names of the tools the agent is given this turn
     * @param  bool  $hasActiveReservation  a current or upcoming reservation, as the request tools need
     * @param  list<string>  $replyLanguages  the languages the hotel replies in (spec 039)
     * @param  bool  $screenedMessage  the input guard found the message trying to override the agent (spec 042)
     * @param  bool  $canSaveEmail  the hotel sends booking updates by email and has no address for this guest (spec 048)
     */
    public function __construct(
        public string $guestFirstName,
        public string $hotelName,
        public string $today,
        public bool $isVip = false,
        public ?array $persona = null,
        public ?array $pitchOffer = null,
        public array $proactiveMessages = [],
        public array $memories = [],
        public bool $hasOfferedRecommendations = false,
        public array $offeredTools = [],
        public bool $hasActiveReservation = false,
        public array $replyLanguages = ['en', 'ar'],
        public bool $screenedMessage = false,
        public bool $canSaveEmail = false,
    ) {}

    /**
     * The same state, with the tools the agent chose from it.
     *
     * @param  list<string>  $offeredTools
     */
    public function withOfferedTools(array $offeredTools): self
    {
        return new self(...[...get_object_vars($this), 'offeredTools' => $offeredTools]);
    }

    public static function for(GuestConciergeAgent $agent): self
    {
        $hotel = $agent->hotel;
        $offer = $agent->pitchTurn?->mayPitch() ? $agent->pitchTurn->offer() : null;
        $pitchOffer = $offer ? ['name' => $offer->name, 'reason' => $offer->reason ?: null] : null;
        [$proactive, $proactivePitch] = self::optional(fn () => self::proactiveMessages($agent), [[], false]);

        return new self(
            guestFirstName: (string) $agent->guest->first_name,
            hotelName: (string) $hotel->name,
            today: now($hotel->timezone ?: config('app.timezone'))->format('l, Y-m-d'),
            isVip: (bool) $agent->guest->is_vip,
            persona: self::optional(fn () => self::persona($agent), null),
            pitchOffer: $pitchOffer,
            proactiveMessages: $proactive,
            memories: self::optional(fn () => self::memories($agent), []),
            hasOfferedRecommendations: $pitchOffer !== null || $proactivePitch
                || self::optional(fn () => self::reservationHasOffered($agent), true),
            // The guest's facts that choose the tools (FR-016). When one cannot be
            // read the tool stays: its own check still refuses if it must.
            hasActiveReservation: self::optional(fn () => (bool) $agent->reservation?->isActive()
                || Reservation::activeFor($hotel, $agent->guest) !== null, true),
            replyLanguages: self::optional(fn () => array_values((array) HotelSettings::for($hotel)
                ->section(SettingsSection::AI_CONCIERGE)['reply_languages']['value']) ?: ['en'], ['en', 'ar']),
            screenedMessage: $agent->screenedMessage,
            canSaveEmail: self::optional(fn () => BookingUpdates::wantsEmailFor($agent->guest, $hotel), false),
        );
    }

    /**
     * An optional part of the state: its value, or the empty one when
     * reading it fails (reported, never thrown at the guest).
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @param  T  $empty
     * @return T
     */
    private static function optional(callable $read, mixed $empty): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);

            return $empty;
        }
    }

    /**
     * How the hotel wants its concierge to present itself, and the languages
     * it replies in (spec 039, FR-011, FR-012). The hotel's own words are
     * quoted on one line each, as data: they set a name or a greeting, never
     * rules. Null when nothing is set by the hotel or its account.
     *
     * @return list<string>|null
     */
    private static function persona(GuestConciergeAgent $agent): ?array
    {
        $section = HotelSettings::for($agent->hotel)->section(SettingsSection::AI_CONCIERGE);
        $value = fn (string $field) => $section[$field]['value'];

        if (collect(['assistant_name', 'tone', 'greeting', 'sign_off', 'reply_languages'])->every(fn (string $field) => $section[$field]['source'] === 'default')) {
            return null;
        }

        $quote = fn (?string $text) => $text === null || trim($text) === ''
            ? null
            : '"'.str_replace(["\r", "\n", '"'], [' ', ' ', "'"], trim($text)).'"';

        $lines = [];

        if ($name = $quote($value('assistant_name'))) {
            $lines[] = "Introduce yourself by the name {$name}.";
        }

        $lines[] = $value('tone') === ConciergeTone::FORMAL->value
            ? 'Use a formal, respectful register.'
            : 'Be warm and friendly.';

        if ($greeting = $quote($value('greeting'))) {
            $lines[] = "When you open a conversation of the day, greet the guest with: {$greeting}.";
        }

        if ($signOff = $quote($value('sign_off'))) {
            $lines[] = "End your replies that close a request with: {$signOff}.";
        }

        $languages = array_values((array) $value('reply_languages')) ?: ['en'];
        $names = array_map(Locale::englishName(...), $languages);
        $lines[] = 'Reply in the guest\'s language when it is one of: '.implode(', ', $names)
            ."; otherwise reply in {$names[0]}.";

        return $lines;
    }

    /**
     * The messages the hotel sent this guest first in the last 24 hours
     * (SPEC-073), and whether one of them offered a recommendation.
     *
     * @return array{0: list<string>, 1: bool}
     */
    private static function proactiveMessages(GuestConciergeAgent $agent): array
    {
        $sent = ProactiveMessage::query()
            ->where('guest_id', $agent->guest->id)
            ->where('status', ProactiveMessageStatus::SENT->value)
            ->where('sent_at', '>=', now()->subDay())
            ->orderBy('sent_at')
            ->get();

        $timezone = $agent->hotel->timezone ?: 'UTC';
        $isPitch = fn (ProactiveMessage $message) => $message->recommendation_id && $message->trigger->isPitch();

        $lines = $sent->map(fn (ProactiveMessage $message) => '- '.$message->sent_at->copy()->setTimezone($timezone)->format('D H:i')
            .($isPitch($message) ? " (recommendation_id {$message->recommendation_id})" : '')
            .': "'.$message->body.'"')->values()->all();

        return [$lines, $sent->contains($isPitch)];
    }

    /**
     * What earlier stays taught the hotel about this guest (SPEC-084), one
     * line each, fenced so a note cannot open a line of instructions.
     *
     * @return list<string>
     */
    private static function memories(GuestConciergeAgent $agent): array
    {
        return app(GuestMemoryService::class)->forConcierge($agent->guest, $agent->hotel)
            ->map(fn (GuestMemory $memory) => "- [{$memory->category->value}] ".self::fenced($memory->content))
            ->values()
            ->all();
    }

    /**
     * Whether the guest was offered a recommendation on this reservation:
     * the ones the recommendations tool lists (SPEC-071).
     */
    private static function reservationHasOffered(GuestConciergeAgent $agent): bool
    {
        return $agent->reservation !== null && Recommendation::query()
            ->where('reservation_id', $agent->reservation->id)
            ->where(fn ($query) => $query->whereNotNull('delivered_at')->orWhereNotNull('pitch_decision_id'))
            ->exists();
    }

    /**
     * One line of guest-derived text, with no way out of its fence: no
     * guest_notes tags, and no line breaks to start a line of its own.
     */
    private static function fenced(string $text): string
    {
        return trim(preg_replace(['/<\s*\/?\s*guest_notes\s*>/i', '/\s+/u'], ['', ' '], $text));
    }
}
