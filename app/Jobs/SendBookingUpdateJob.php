<?php

namespace App\Jobs;

use App\Contracts\HasHotel;
use App\Enums\BookingUpdateKind;
use App\Enums\BookingUpdateOutcome;
use App\Enums\QueueLane;
use App\Jobs\Concerns\SkipsWhenHotelSuspended;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Models\Guest;
use App\Models\Hotel;
use App\Notifications\BookingUpdateNotification;
use App\Services\Bookings\BookingUpdates;
use App\Services\WhatsAppMessageService;
use App\Support\Ai\ConversationAppender;
use App\Support\Localization\Locale;
use App\Support\PhoneNumber;
use App\Support\Settings\HotelSettings;
use App\Support\Tenancy\TenantContext;
use App\Support\WhatsApp\MessagingWindow;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tells a guest what happened to their booking (spec 048), by WhatsApp and by
 * email, whichever the hotel has switched on. Neither replaces the other: a
 * closed WhatsApp window does not turn on an email the hotel switched off.
 *
 * - At most one message per change and channel: the batch is claimed first,
 *   and a channel is marked before its call, so a second worker never repeats
 *   a message that may have gone out.
 * - The text is fixed and built from the records as they are now. No AI, no
 *   credits, and it is sent to a guest who opted out of offers: it is about
 *   their own booking.
 * - Failures are recorded, never thrown: a message never undoes the change.
 */
class SendBookingUpdateJob implements HasHotel, ShouldQueue
{
    use Queueable;
    use SkipsWhenHotelSuspended {
        middleware as private suspensionMiddleware;
    }

    /** Pauses between a channel's three attempts, in milliseconds. */
    public const RETRY_BACKOFF_MS = [1000, 3000];

    /** Longer than $timeout, so a claim still being worked on is never taken over. */
    public const STALE_CLAIM_MINUTES = 5;

    public int $timeout = 240;

    /** Waiting behind the guest's previous message is a release, not a failure. */
    public int $maxExceptions = 3;

    public function __construct(public string $batchId, public string $guestId)
    {
        // A guest is waiting on the other end (spec 017 FR-020).
        $this->onQueue(QueueLane::REALTIME->value);
    }

    public function hotelId(): ?string
    {
        return BookingUpdate::withoutGlobalScope('hotel')->where('batch_id', $this->batchId)->value('hotel_id');
    }

    /**
     * One message per guest at a time, so two changes arrive in order.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            ...$this->suspensionMiddleware(),
            (new WithoutOverlapping('booking-updates:'.$this->guestId))->releaseAfter(5)->expireAfter($this->timeout + 30),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(BookingUpdates::UNSETTLED_MINUTES);
    }

    public function handle(WhatsAppMessageService $whatsApp, BookingUpdates $updates): void
    {
        $claimed = $updates->claim($this->batchId, self::STALE_CLAIM_MINUTES);

        if ($claimed->isEmpty()) {
            return;
        }

        TenantContext::runForHotel($claimed->first()->hotel_id, function () use ($claimed, $whatsApp, $updates): void {
            try {
                $this->tell($claimed, $whatsApp, $updates);
            } catch (Throwable $e) {
                report($e);
            }

            $updates->settle($claimed);
        });
    }

    /**
     * The job died for good, or the hotel is suspended: staff see the guest
     * was not told instead of a message that never settles.
     */
    public function failed(?Throwable $exception): void
    {
        if ($hotelId = $this->hotelId()) {
            TenantContext::runForHotel($hotelId, fn () => app(BookingUpdates::class)->settle(
                BookingUpdate::query()->where('batch_id', $this->batchId)->get(),
            ));
        }
    }

    /**
     * @param  Collection<int, BookingUpdate>  $updates
     */
    private function tell(Collection $updates, WhatsAppMessageService $whatsApp, BookingUpdates $record): void
    {
        $guest = Guest::findOrFail($this->guestId);
        $hotel = Hotel::with('hotelGroup')->findOrFail($updates->first()->hotel_id);
        $settings = HotelSettings::for($hotel);
        $phone = PhoneNumber::digits($guest->phone_number);
        [$subject, $text] = $this->message($updates, $guest, $hotel);

        $sent = $this->channel($updates, $record, 'whatsapp', match (true) {
            ! $settings->get('bookings.guest_whatsapp_updates') => BookingUpdateOutcome::OFF,
            $phone === null => BookingUpdateOutcome::NO_ADDRESS,
            ! MessagingWindow::isOpen($phone) => BookingUpdateOutcome::WINDOW_CLOSED,
            default => null,
        }, function () use ($whatsApp, $phone, $text) {
            // A lost connection is not tried again: WhatsApp may have the message.
            retry(self::RETRY_BACKOFF_MS, fn () => $whatsApp->send($phone, $text), 0, fn (Throwable $e) => ! $e instanceof ConnectionException);
        });

        if ($sent) {
            // The guest has it: failing to note it in the conversation changes nothing.
            rescue(fn () => app(ConversationAppender::class)->appendAssistantMessage($guest, $text, ['booking_update' => true]));
        }

        $this->channel($updates, $record, 'email', match (true) {
            ! $settings->get('bookings.guest_email_updates') => BookingUpdateOutcome::OFF,
            ! $guest->email => BookingUpdateOutcome::NO_ADDRESS,
            default => null,
        }, function () use ($guest, $hotel, $subject, $text) {
            retry(self::RETRY_BACKOFF_MS, fn () => Notification::route('mail', $guest->email)
                ->notify(new BookingUpdateNotification($hotel->name, $subject, $text, Locale::forGuest($guest))));
        });
    }

    /**
     * One channel, unless an earlier attempt already settled it.
     *
     * @param  Collection<int, BookingUpdate>  $updates
     * @param  'whatsapp'|'email'  $channel
     * @param  BookingUpdateOutcome|null  $unavailable  why it cannot be used, or null to send
     * @return bool whether this call sent it
     */
    private function channel(Collection $updates, BookingUpdates $record, string $channel, ?BookingUpdateOutcome $unavailable, callable $send): bool
    {
        if ($updates->first()->{$channel} !== null) {
            return false;
        }

        if ($unavailable !== null) {
            $record->setOutcome($updates, $channel, $unavailable);

            return false;
        }

        $record->setOutcome($updates, $channel, BookingUpdateOutcome::SENDING);

        try {
            $send();
        } catch (Throwable $e) {
            report($e);
            $record->setOutcome($updates, $channel, BookingUpdateOutcome::FAILED);

            return false;
        }

        $record->setOutcome($updates, $channel, BookingUpdateOutcome::SENT);
        $this->logDelay($updates, $channel);

        return true;
    }

    /**
     * @param  Collection<int, BookingUpdate>  $updates
     * @return array{0: string, 1: string} the email subject and the text
     */
    private function message(Collection $updates, Guest $guest, Hotel $hotel): array
    {
        $update = $updates->first();
        $locale = Locale::forGuest($guest);
        $bookings = Booking::withTrashed()->whereKey($updates->pluck('booking_id'))
            ->orderBy('scheduled_date')->orderBy('scheduled_time')->orderBy('id')->get();
        $key = $update->kind->value;
        $replacements = [
            'first_name' => $guest->first_name ?: __('booking_updates.guest', [], $locale),
            'hotel' => $hotel->name,
            'reference' => (string) $bookings->first()?->reference,
            'booking' => $bookings->first() ? $this->describe($bookings->first(), $locale) : '',
        ];
        $lines = [__("booking_updates.{$key}", $replacements, $locale)];

        if ($update->kind === BookingUpdateKind::RESERVATION_ENDED) {
            $lines = [...$lines, ...$bookings->map(fn (Booking $booking) => '- '.$this->describe($booking, $locale))];
        }

        if ($update->kind === BookingUpdateKind::MOVED && $bookings->first()?->isAwaitingApproval()) {
            $lines[] = __('booking_updates.still_waiting', [], $locale);
        }

        if ($update->guest_note !== null) {
            $lines[] = $update->guest_note;
        }

        return [__("booking_updates.subjects.{$key}", $replacements, $locale), implode("\n", $lines)];
    }

    /**
     * "Sunset cruise on 2026-12-24 at 17:30 (ref. DCB-4K2P)", without the
     * date or time it does not have.
     */
    private function describe(Booking $booking, string $locale): string
    {
        $schedule = BookingUpdates::scheduleOf($booking);

        return $schedule['item_name']
            .($schedule['date'] !== null ? ' '.__('booking_updates.on_date', ['date' => $schedule['date']], $locale) : '')
            .($schedule['time'] !== null ? ' '.__('booking_updates.at_time', ['time' => $schedule['time']], $locale) : '')
            .' '.__('booking_updates.reference', ['reference' => $booking->reference], $locale);
    }

    /**
     * How long the guest waited after the change (SC-002).
     *
     * @param  Collection<int, BookingUpdate>  $updates
     */
    private function logDelay(Collection $updates, string $channel): void
    {
        Log::info('Booking update sent', [
            'batch_id' => $this->batchId,
            'channel' => $channel,
            'seconds_after_change' => (int) $updates->first()->created_at->diffInSeconds(now()),
        ]);
    }
}
