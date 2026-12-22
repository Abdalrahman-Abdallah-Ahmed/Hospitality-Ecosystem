<?php

namespace App\Services\Bookings;

use App\Enums\BookingStatus;
use App\Enums\BookingUpdateKind;
use App\Enums\BookingUpdateOutcome;
use App\Enums\BookingUpdateStatus;
use App\Jobs\SendBookingUpdateJob;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\Guest;
use App\Models\Hotel;
use App\Services\ActivityAvailabilityService;
use App\Support\Audit\EventLogger;
use App\Support\Settings\HotelSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records that a guest must be told about a change to their booking, and how
 * that ended (spec 048). The only way a guest message about a booking starts.
 *
 * record() runs inside the transaction that changes the booking, with the
 * booking's lock held, so a change and its message are saved together or not
 * at all. SendBookingUpdateJob sends it after the commit.
 *
 * A change made before the last message went out replaces that message, so
 * the guest reads the final state once. A message a worker has already
 * claimed is left alone, and the new one follows it.
 *
 * Every query names the hotel or the booking: AI tools run without tenant
 * context.
 */
class BookingUpdates
{
    /** A message still unsettled after this long was lost with its job. */
    public const UNSETTLED_MINUTES = 15;

    /**
     * @param  array<string, mixed>|null  $previousSchedule  what the guest knew before a move (scheduleOf())
     * @param  string|null  $batchId  set to send several bookings in one message; the caller then calls send()
     */
    public function record(Booking $booking, BookingUpdateKind $kind, ?string $guestNote = null, ?array $previousSchedule = null, ?string $batchId = null): void
    {
        if ($this->isOver($booking)) {
            return;
        }

        $replaced = $this->supersedeUnsent($booking, $kind);

        if ($kind === BookingUpdateKind::MOVED) {
            // The guest does not know the booking is confirmed yet, so that is
            // still the news, now with the new details.
            if ($replaced->contains(fn (BookingUpdate $update) => $update->kind === BookingUpdateKind::CONFIRMED)) {
                $kind = BookingUpdateKind::CONFIRMED;
                $previousSchedule = null;
            } else {
                $previousSchedule = $replaced->first()?->previous_schedule ?? $previousSchedule;

                // Moved back to what the guest already knows.
                if ($previousSchedule == self::scheduleOf($booking)) {
                    return;
                }
            }
        }

        $update = BookingUpdate::create([
            'hotel_id' => $booking->hotel_id,
            'booking_id' => $booking->id,
            'guest_id' => $booking->guest_id,
            'batch_id' => $batchId ?? (string) Str::uuid7(),
            'kind' => $kind,
            'status' => BookingUpdateStatus::PENDING,
            'guest_note' => trim((string) $guestNote) ?: null,
            'previous_schedule' => $previousSchedule,
        ]);

        if ($batchId === null) {
            SendBookingUpdateJob::dispatch($update->batch_id, $update->guest_id)->afterCommit();
        }
    }

    /**
     * Queue a batch once the surrounding transaction commits. A batch in
     * which nothing was recorded sends nothing.
     */
    public function send(string $batchId, string $guestId): void
    {
        if (BookingUpdate::withoutGlobalScope('hotel')->where('batch_id', $batchId)->exists()) {
            SendBookingUpdateJob::dispatch($batchId, $guestId)->afterCommit();
        }
    }

    /**
     * What a guest knows about when and what they booked.
     *
     * @return array{activity_id: ?string, item_name: ?string, date: ?string, time: ?string}
     */
    public static function scheduleOf(Booking $booking): array
    {
        return [
            'activity_id' => $booking->activity_id,
            'item_name' => $booking->item_name,
            'date' => $booking->scheduled_date?->toDateString(),
            'time' => $booking->scheduled_time !== null ? substr($booking->scheduled_time, 0, 5) : null,
        ];
    }

    /**
     * The Concierge's reply is what tells a guest their booking was confirmed
     * at once. When it was never sent, or a fixed text went out instead, they
     * are told by a booking update. Repeating this sends nothing more.
     *
     * `$until` is when the guest's next turn began: that turn's own reply
     * tells them what it booked.
     */
    public function replyLost(Guest $guest, CarbonInterface $since, ?CarbonInterface $until = null): void
    {
        $ids = Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $guest->hotel_id)
            ->where('guest_id', $guest->id)
            ->where('auto_confirmed_at', '>=', $since)
            ->when($until, fn ($query) => $query->where('auto_confirmed_at', '<=', $until))
            ->where('status', BookingStatus::CONFIRMED->value)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $booking = Booking::withoutGlobalScope('hotel')->lockForUpdate()->find($id);

                if ($booking?->status === BookingStatus::CONFIRMED && ! BookingUpdate::withoutGlobalScope('hotel')->where('booking_id', $id)->exists()) {
                    $this->record($booking, BookingUpdateKind::CONFIRMED);
                }
            });
        }
    }

    /**
     * Take a batch to send, or nothing when another worker has it or a newer
     * change replaced it. A claim left by a worker that died is taken over:
     * a channel it had started counts as failed, because the message may have
     * gone out and must not go out twice.
     *
     * @return Collection<int, BookingUpdate>
     */
    public function claim(string $batchId, int $staleAfterMinutes): Collection
    {
        $batch = fn () => BookingUpdate::withoutGlobalScope('hotel')->where('batch_id', $batchId);

        $claimed = $batch()
            ->where(fn ($query) => $query
                ->where('status', BookingUpdateStatus::PENDING->value)
                ->orWhere(fn ($query) => $query
                    ->where('status', BookingUpdateStatus::SENDING->value)
                    ->where('claimed_at', '<', now()->subMinutes($staleAfterMinutes))))
            ->update(['status' => BookingUpdateStatus::SENDING->value, 'claimed_at' => now()]);

        if ($claimed === 0) {
            return collect();
        }

        $updates = $batch()->where('status', BookingUpdateStatus::SENDING->value)->orderBy('id')->get();

        foreach (['whatsapp', 'email'] as $channel) {
            if ($updates->contains($channel, BookingUpdateOutcome::SENDING)) {
                $this->setOutcome($updates, $channel, BookingUpdateOutcome::FAILED);
            }
        }

        return $updates;
    }

    /**
     * Save one channel's outcome on every row of the message.
     *
     * @param  Collection<int, BookingUpdate>  $updates
     * @param  'whatsapp'|'email'  $channel
     */
    public function setOutcome(Collection $updates, string $channel, BookingUpdateOutcome $outcome): void
    {
        BookingUpdate::withoutGlobalScope('hotel')->whereKey($updates->modelKeys())->update([$channel => $outcome->value]);
        $updates->each(fn (BookingUpdate $update) => $update->forceFill([$channel => $outcome])->syncOriginal());
    }

    /**
     * Close the message: told when any channel reached the guest. A channel
     * with no result by now never got one, so it counts as failed.
     *
     * @param  Collection<int, BookingUpdate>  $updates
     */
    public function settle(Collection $updates): void
    {
        $bookings = Booking::withoutGlobalScope('hotel')->withTrashed()->findMany($updates->pluck('booking_id'))->keyBy('id');

        foreach ($updates as $update) {
            $known = fn (?BookingUpdateOutcome $outcome) => in_array($outcome, [null, BookingUpdateOutcome::SENDING], true)
                ? BookingUpdateOutcome::FAILED
                : $outcome;
            $outcomes = ['whatsapp' => $known($update->whatsapp), 'email' => $known($update->email)];
            $status = in_array(BookingUpdateOutcome::SENT, $outcomes, true) ? BookingUpdateStatus::TOLD : BookingUpdateStatus::NOT_TOLD;

            // Another worker may have settled it since it was read.
            $settled = BookingUpdate::withoutGlobalScope('hotel')
                ->whereKey($update->id)
                ->whereIn('status', [BookingUpdateStatus::PENDING->value, BookingUpdateStatus::SENDING->value])
                ->update([...array_map(fn (BookingUpdateOutcome $outcome) => $outcome->value, $outcomes), 'status' => $status->value, 'settled_at' => now()]);

            $update->refresh();

            if ($settled === 1 && $booking = $bookings->get($update->booking_id)) {
                EventLogger::record($booking, 'guest_notified', changes: array_filter([
                    'kind' => $update->kind->value,
                    'status' => $status->value,
                    'whatsapp' => $outcomes['whatsapp']->value,
                    'email' => $outcomes['email']->value,
                    'reason' => $update->reason(),
                ]));
            }
        }
    }

    /**
     * Close the messages of a hotel whose job was lost, so staff see the
     * guest was not told (FR-016). A job that turns up later finds nothing to
     * claim, so nothing goes out late.
     */
    public function settleLost(Hotel $hotel): void
    {
        $this->settle($this->lost()->where('hotel_id', $hotel->id)->orderBy('id')->get());
    }

    /**
     * Messages no worker will settle any more, in every hotel.
     */
    public function lost(): Builder
    {
        return BookingUpdate::withoutGlobalScope('hotel')
            ->whereIn('status', [BookingUpdateStatus::PENDING->value, BookingUpdateStatus::SENDING->value])
            ->where(DB::raw('coalesce(claimed_at, created_at)'), '<', now()->subMinutes(self::UNSETTLED_MINUTES));
    }

    /**
     * Whether an address would be used and is missing: the only time the
     * Concierge may ask for one or save it (FR-031).
     */
    public static function wantsEmailFor(Guest $guest, Hotel $hotel): bool
    {
        return blank($guest->email) && HotelSettings::for($hotel)->get('bookings.guest_email_updates');
    }

    /**
     * Nothing about a booking whose last day has passed is news (FR-012).
     */
    private function isOver(Booking $booking): bool
    {
        return $booking->last_date !== null
            && $booking->last_date->toDateString() < app(ActivityAvailabilityService::class)->today(Hotel::findOrFail($booking->hotel_id));
    }

    /**
     * Replace the messages about this booking no worker has taken yet. The
     * row lock makes a worker's claim wait, then find nothing. Staff's answer
     * to a cancellation request carries their note, so only the end of the
     * booking replaces it.
     *
     * @return Collection<int, BookingUpdate>
     */
    private function supersedeUnsent(Booking $booking, BookingUpdateKind $by): Collection
    {
        $kinds = match (true) {
            $by->endsBooking() => BookingUpdateKind::cases(),
            $by === BookingUpdateKind::CANCELLATION_DECLINED => [],
            default => [BookingUpdateKind::CONFIRMED, BookingUpdateKind::MOVED],
        };

        $unsent = BookingUpdate::withoutGlobalScope('hotel')
            ->where('booking_id', $booking->id)
            ->where('status', BookingUpdateStatus::PENDING->value)
            ->whereIn('kind', array_map(fn (BookingUpdateKind $kind) => $kind->value, $kinds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $unsent->each(fn (BookingUpdate $update) => $update->update(['status' => BookingUpdateStatus::SUPERSEDED]));

        return $unsent;
    }
}
