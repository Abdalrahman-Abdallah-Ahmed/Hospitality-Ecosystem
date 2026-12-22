<?php

namespace App\Jobs;

use App\Enums\QueueLane;
use App\Models\Booking;
use App\Models\Hotel;
use App\Services\Bookings\BookingUpdates;
use App\Services\BookingService;
use App\Services\CreationNotificationService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Follows up on bookings nobody is waiting on a request for (spec 048), every
 * 5 minutes: staff are reminded once of a guest's booking they have not
 * answered, and guest messages whose job was lost are closed as not told, so
 * staff can call the guest instead.
 *
 * It never changes a booking's status: a booking does not expire.
 */
class FollowUpBookingsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(BookingUpdates $updates, BookingService $bookings, CreationNotificationService $notices): void
    {
        Hotel::query()
            // Only hotels with something due: this runs every 5 minutes.
            ->where(fn ($query) => $query
                ->whereIn('id', $updates->lost()->select('hotel_id'))
                ->orWhereIn('id', $this->due()->select('hotel_id')))
            ->where('is_active', true)
            ->notSuspended()
            ->orderBy('id')
            ->chunkById(100, function ($hotels) use ($updates, $bookings, $notices): void {
                foreach ($hotels as $hotel) {
                    TenantContext::runForHotel($hotel->id, function () use ($hotel, $updates, $bookings, $notices): void {
                        // Each on its own, so one failing does not hold back the other.
                        rescue(fn () => $updates->settleLost($hotel));
                        rescue(fn () => $this->remindStaff($bookings, $notices));
                    });
                }
            });
    }

    /** Bookings whose one reminder is due, in the hotels in scope. */
    private function due(): Builder
    {
        return Booking::query()->awaitingApproval()->where('approval_reminder_at', '<=', now());
    }

    private function remindStaff(BookingService $bookings, CreationNotificationService $notices): void
    {
        $this->due()
            ->chunkById(200, function ($waiting) use ($bookings, $notices): void {
                foreach ($waiting as $booking) {
                    // Taken before the notice goes out, so a later run never repeats it.
                    if ($bookings->claimApprovalReminder($booking)) {
                        $notices->conciergeBookingReminder($booking);
                    }
                }
            });
    }
}
