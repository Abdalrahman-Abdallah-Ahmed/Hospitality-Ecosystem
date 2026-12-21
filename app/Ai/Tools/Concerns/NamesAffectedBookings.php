<?php

namespace App\Ai\Tools\Concerns;

use App\Models\Booking;
use App\Support\Bookings\AffectedBookings;
use Illuminate\Support\Collection;

/**
 * How the Admin AI's reservation tools name the activity bookings a change
 * ends (spec 046, FR-031): in the confirmation the admin reads before saying
 * yes, and in the result.
 */
trait NamesAffectedBookings
{
    /**
     * Added to a confirmation. Empty when no booking is affected.
     */
    private function bookingsNotice(AffectedBookings $affected, string $locale): string
    {
        $arabic = $locale === 'ar';
        $notice = '';

        if ($affected->cancelled->isNotEmpty()) {
            $notice .= ($arabic ? ' سيتم إلغاء حجوزات الأنشطة التالية: ' : ' These activity bookings will be cancelled: ')
                .$this->bookingList($affected->cancelled).'.';
        }

        if ($affected->keptPrepaid->isNotEmpty()) {
            $notice .= ($arabic ? ' ستبقى الحجوزات التالية لأنها مدفوعة مسبقًا، ويلزم اتخاذ قرار بشأنها: ' : ' These are prepaid and stay for you to decide: ')
                .$this->bookingList($affected->keptPrepaid).'.';
        }

        return $notice;
    }

    /**
     * Added to a result written as a sentence.
     */
    private function bookingsOutcome(AffectedBookings $affected): string
    {
        return collect([
            'Activity bookings cancelled' => $affected->cancelled,
            'Prepaid activity bookings kept, for staff to decide' => $affected->keptPrepaid,
            'Activity bookings that need attention' => $affected->needsAttention,
        ])
            ->filter(fn (Collection $bookings) => $bookings->isNotEmpty())
            ->map(fn (Collection $bookings, string $label) => " {$label}: {$this->bookingList($bookings)}.")
            ->implode('');
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     */
    private function bookingList(Collection $bookings): string
    {
        return $bookings
            ->map(fn (Booking $booking) => trim("{$booking->reference} {$booking->item_name} {$booking->scheduled_date?->toDateString()}"))
            ->implode(', ');
    }
}
