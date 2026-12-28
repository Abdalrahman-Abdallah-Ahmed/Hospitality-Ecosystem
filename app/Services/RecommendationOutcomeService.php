<?php

namespace App\Services;

use App\Enums\AttributionMethod;
use App\Enums\OutcomeType;
use App\Enums\RecommendationStatus;
use App\Models\Booking;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The only sanctioned way to write a recommendation outcome.
 *
 * Its job is enforcing the rules that keep the conversion figure honest: every
 * row states how we found out, the evidence level is derived from that rather
 * than supplied alongside it, a weaker source never overwrites a stronger one,
 * and an unsure classification is recorded as "delivered" instead of being
 * rounded up into an acceptance.
 */
class RecommendationOutcomeService
{
    public function record(
        Recommendation $recommendation,
        OutcomeType $outcome,
        AttributionMethod $method,
        ?Booking $booking = null,
        array $attributes = [],
    ): RecommendationOutcome {
        $this->guard($recommendation, $outcome, $method, $booking, $attributes);

        $outcome = $this->applyConfidenceFloor($outcome, $method, $attributes);

        $existing = $this->existingOutcome($recommendation);

        // A stronger method always wins; a weaker one never overwrites it.
        // This is what stops the nightly job replacing "the guest told us no"
        // with "they booked it anyway, probably".
        if ($existing && $existing->attribution_method->precedence() > $method->precedence()) {
            return $existing;
        }

        $occurredAt = isset($attributes['occurred_at'])
            ? Carbon::parse($attributes['occurred_at'])
            : ($booking?->created_at ?? Carbon::now());

        $payload = [
            'hotel_id' => $recommendation->hotel_id,
            'booking_id' => $booking?->id,
            'stay_id' => $booking?->stay_id ?? $recommendation->reservation?->stay?->id,
            'outcome' => $outcome->value,
            'attribution_method' => $method->value,
            // Derived, never accepted from the caller — see guard().
            'evidence_level' => $method->evidenceLevel()->value,
            'channel' => $attributes['channel'] ?? null,
            'recorded_by_user_id' => $attributes['recorded_by_user_id'] ?? null,
            // What was committed, not what was settled. Settlement is a
            // separate fact on the transactions linked to the booking.
            'expected_value' => $booking?->expected_value ?? $recommendation->activity?->price,
            'currency' => $booking?->currency ?? $recommendation->activity?->currency,
            'minutes_to_outcome' => $this->minutesToOutcome($recommendation, $occurredAt),
            'decline_reason' => $attributes['decline_reason'] ?? null,
            'evidence_quote' => $attributes['evidence_quote'] ?? null,
            'confidence' => $attributes['confidence'] ?? null,
            'context' => $this->contextWithSuperseded($existing, $outcome, $method, $attributes),
            'occurred_at' => $occurredAt,
        ];

        if ($existing) {
            $existing->update($payload);

            return $existing->refresh();
        }

        return RecommendationOutcome::create([
            ...$payload,
            'recommendation_id' => $recommendation->id,
        ]);
    }

    /**
     * A guest booked in chat an activity that was recommended for their
     * reservation but never offered to them: they asked for it themselves, so
     * the booking carries no recommendation_id. The same guess the nightly job
     * makes (INFERRED, L2, inside the attribution window), made at once, so
     * the Concierge does not go on to offer what they already booked.
     */
    public function matchChatBooking(Booking $booking): void
    {
        if ($booking->recommendation_id || ! $booking->activity_id || ! $booking->reservation_id) {
            return;
        }

        $unoffered = Recommendation::withoutGlobalScope('hotel')
            ->where('hotel_id', $booking->hotel_id)
            ->where('reservation_id', $booking->reservation_id)
            ->where('activity_id', $booking->activity_id)
            ->offerable()
            ->orderByDesc('recommended_at')
            ->get();

        $context = self::matcherContext();
        $windowOpensAt = $booking->created_at->copy()->subHours($context['attribution_window_hours']);

        // One booking proves one recommendation: the latest.
        $latest = $unoffered->first();

        if ($latest?->recommended_at?->betweenIncluded($windowOpensAt, $booking->created_at)) {
            $this->record($latest, OutcomeType::BOOKED, AttributionMethod::INFERRED, $booking, [
                'channel' => $booking->channel,
                'context' => $context,
                'occurred_at' => $booking->created_at,
            ]);
        }

        $unoffered->each(fn (Recommendation $recommendation) => $this->closeUnoffered($recommendation));
    }

    /**
     * The guest already booked the activity, so it is no longer offered.
     * delivered_at stays empty: a booking we only matched says nothing about
     * whether our offer reached anyone.
     */
    public function closeUnoffered(Recommendation $recommendation): void
    {
        if ($recommendation->isOfferable()) {
            $recommendation->update(['status' => RecommendationStatus::PURCHASED]);
        }
    }

    /**
     * What an inferred outcome records about how it was matched.
     *
     * @return array{attribution_window_hours: int, matcher_version: mixed}
     */
    public static function matcherContext(): array
    {
        return [
            'attribution_window_hours' => (int) config('recommendations.attribution.window_hours'),
            'matcher_version' => config('recommendations.attribution.matcher_version'),
        ];
    }

    /**
     * The booking credited to a recommendation is worth something else now:
     * its party or activity changed (spec 046, FR-022). The outcome itself
     * stands.
     */
    public function followBookingValue(Booking $booking): void
    {
        RecommendationOutcome::withoutGlobalScope('hotel')
            ->where('hotel_id', $booking->hotel_id)
            ->where('booking_id', $booking->id)
            ->where('outcome', OutcomeType::BOOKED->value)
            ->get()
            ->each->update(['expected_value' => $booking->expected_value, 'currency' => $booking->currency]);
    }

    /**
     * The integrity rules. Each exists because breaking it produces a number
     * nobody can trust.
     */
    private function guard(
        Recommendation $recommendation,
        OutcomeType $outcome,
        AttributionMethod $method,
        ?Booking $booking,
        array $attributes,
    ): void {
        if (array_key_exists('evidence_level', $attributes)) {
            throw new RuntimeException(
                'evidence_level is derived from attribution_method and must not be supplied.'
            );
        }

        if ($outcome === OutcomeType::BOOKED && ! $booking) {
            throw new RuntimeException(__('A booked outcome must carry the booking that proves it.'));
        }

        if ($method === AttributionMethod::INFERRED && ! $outcome->reachableByInference()) {
            throw new RuntimeException(
                "A {$outcome->value} outcome cannot be inferred — a matching job only ever sees bookings."
            );
        }

        if ($booking && $booking->hotel_id !== $recommendation->hotel_id) {
            throw new RuntimeException(__('The booking belongs to a different hotel.'));
        }
    }

    /**
     * An unsure classification is recorded as DELIVERED, not as a guessed
     * decision. "We'll see" is not a yes, and politeness reads as agreement
     * far more readily in some languages than in English — rounding ambiguity
     * up into acceptance inflates every number downstream.
     */
    private function applyConfidenceFloor(
        OutcomeType $outcome,
        AttributionMethod $method,
        array $attributes,
    ): OutcomeType {
        if ($method !== AttributionMethod::CONVERSATIONAL) {
            return $outcome;
        }

        if (! in_array($outcome, [OutcomeType::ACCEPTED, OutcomeType::DECLINED], true)) {
            return $outcome;
        }

        $confidence = $attributes['confidence'] ?? null;
        $threshold = (float) config('recommendations.conversational.confidence_threshold');

        return $confidence !== null && (float) $confidence < $threshold
            ? OutcomeType::DELIVERED
            : $outcome;
    }

    private function existingOutcome(Recommendation $recommendation): ?RecommendationOutcome
    {
        return RecommendationOutcome::withoutGlobalScope('hotel')
            ->where('recommendation_id', $recommendation->id)
            ->first();
    }

    /**
     * The row is upserted, so an overwrite would erase what the earlier
     * outcome rested on — the guest's quoted "yes" disappears the moment the
     * booking lands. The replaced evidence is carried into context.superseded
     * instead, each statement kept next to the classification it supported:
     * copying an old quote onto the new row would put "no, too expensive" on
     * a BOOKED row for a guest who later booked anyway.
     *
     * A re-record of the same classification on the same evidence (the
     * nightly job running twice) appends nothing, but the chain is always
     * carried forward.
     */
    private function contextWithSuperseded(
        ?RecommendationOutcome $existing,
        OutcomeType $outcome,
        AttributionMethod $method,
        array $attributes,
    ): ?array {
        $context = $attributes['context'] ?? null;
        $chain = $existing?->context['superseded'] ?? [];

        if ($existing && ! $this->restates($existing, $outcome, $method, $attributes)) {
            $chain[] = [
                'outcome' => $existing->outcome->value,
                'attribution_method' => $existing->attribution_method->value,
                'evidence_quote' => $existing->evidence_quote,
                'confidence' => $existing->confidence,
                'decline_reason' => $existing->decline_reason,
                'occurred_at' => $existing->occurred_at?->toIso8601String(),
            ];
        }

        if ($chain === []) {
            return $context;
        }

        return [...($context ?? []), 'superseded' => $chain];
    }

    private function restates(
        RecommendationOutcome $existing,
        OutcomeType $outcome,
        AttributionMethod $method,
        array $attributes,
    ): bool {
        return $existing->outcome === $outcome
            && $existing->attribution_method === $method
            && $existing->evidence_quote === ($attributes['evidence_quote'] ?? null)
            && $existing->decline_reason === ($attributes['decline_reason'] ?? null);
    }

    /**
     * How long the guest took to act, from when they were offered it — or,
     * when delivery was never measured, from when it was made. For a
     * recommendation generated days before the guest saw it, the two differ
     * by days. Null when it cannot be computed — never zero, which would
     * read as "acted instantly".
     */
    private function minutesToOutcome(Recommendation $recommendation, Carbon $occurredAt): ?int
    {
        $from = $recommendation->delivered_at ?? $recommendation->recommended_at;

        if (! $from) {
            return null;
        }

        $minutes = $from->diffInMinutes($occurredAt, absolute: false);

        return $minutes >= 0 ? (int) $minutes : null;
    }
}
