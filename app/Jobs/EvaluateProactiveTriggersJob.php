<?php

namespace App\Jobs;

use App\Enums\AiFeature;
use App\Enums\ProactiveMessageStatus;
use App\Enums\ProactiveTrigger;
use App\Enums\QueueLane;
use App\Models\Hotel;
use App\Models\ProactiveMessage;
use App\Models\Subscription;
use App\Services\Proactive\ProactiveTriggerFinder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds the proactive messages each hotel's triggers call for, records each
 * once, and hands the ones now due to SendProactiveMessageJob (SPEC-073).
 *
 * Inserting is idempotent — the unique (hotel, guest, trigger, event) key
 * ignores a row that already exists — so the sweep, a retry and an approval
 * dispatching it at the same moment never create a second message.
 *
 * Only hotels that switched proactive messaging on are looked at.
 */
class EvaluateProactiveTriggersJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        // Limit to the approved-recommendation trigger of one reservation:
        // an approval does not wait for the next sweep.
        public ?string $reservationId = null,
        public ?string $hotelId = null,
    ) {
        // Short and not AI work: it must never wait behind a long LLM job (spec 017 FR-020).
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    /**
     * Evaluate a reservation right after one of its recommendations was
     * approved.
     */
    public static function forReservation(string $hotelId, string $reservationId): void
    {
        dispatch(new self($reservationId, $hotelId));
    }

    public function handle(ProactiveTriggerFinder $finder): void
    {
        $hotels = Hotel::query()
            ->where('is_active', true)
            ->notSuspended()
            // A read-only account sends no proactive messages (spec 034, FR-015).
            ->whereNotIn('hotel_group_id', Subscription::query()->readOnly()->select('hotel_group_id'))
            ->when($this->hotelId, fn ($query) => $query->whereKey($this->hotelId))
            // Settings inherit from the account (spec 039): one query, not one per hotel.
            ->with('hotelGroup.subscription')
            ->get()
            ->filter(fn (Hotel $hotel) => $hotel->proactiveSettings()->enabled)
            // A plan without proactive messages, like Free, sends none (spec 044, FR-012).
            ->filter(fn (Hotel $hotel) => $hotel->hotelGroup?->subscription?->includesAiFeature(AiFeature::PROACTIVE) !== false);

        foreach ($hotels as $hotel) {
            TenantContext::runForHotel($hotel->id, fn () => $this->evaluate($hotel, $finder));
        }
    }

    private function evaluate(Hotel $hotel, ProactiveTriggerFinder $finder): void
    {
        $settings = $hotel->proactiveSettings();
        $triggers = $this->reservationId
            ? [ProactiveTrigger::RECOMMENDATION_APPROVED]
            : ProactiveTrigger::cases();
        $now = now();

        foreach ($triggers as $trigger) {
            if (! $settings->triggerEnabled($trigger)) {
                continue;
            }

            $rows = array_map(fn (array $row) => [
                ...$row,
                'id' => (string) Str::uuid7(),
                'status' => ProactiveMessageStatus::SCHEDULED->value,
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ], $finder->find($hotel, $trigger, $now, $this->reservationId));

            if ($rows !== []) {
                DB::table('proactive_messages')->insertOrIgnore($rows);
            }
        }

        ProactiveMessage::query()
            ->where('hotel_id', $hotel->id)
            ->where('status', ProactiveMessageStatus::SCHEDULED->value)
            ->where('due_at', '<=', $now)
            ->pluck('id')
            ->each(fn (string $id) => SendProactiveMessageJob::dispatch($id));
    }
}
