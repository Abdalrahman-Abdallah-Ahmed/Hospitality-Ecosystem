<?php

namespace App\Http\Controllers\Reservations;

use App\Enums\BookingEndCause;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReservationBookingImpactRequest;
use App\Http\Resources\AffectedBookingsResource;
use App\Models\Reservation;
use App\Models\Stay;
use App\Services\ReservationBookings;
use Illuminate\Http\JsonResponse;

/**
 * Which activity bookings a change to a reservation would cancel, before
 * anyone makes it (spec 046, FR-031). Whoever may make the change may see
 * this: it needs no booking permission.
 */
class ReservationBookingImpactController extends Controller
{
    public function __invoke(ReservationBookingImpactRequest $request, Reservation $reservation, ReservationBookings $bookings): JsonResponse
    {
        [$ability, $target, $cause] = match ($request->validated('action')) {
            'cancel' => ['update', $reservation, BookingEndCause::RESERVATION_CANCELLED],
            'no_show' => ['noShow', $reservation, BookingEndCause::RESERVATION_NO_SHOW],
            'check_out' => ['checkOut', [Stay::class, $reservation], BookingEndCause::EARLY_CHECK_OUT],
            'delete' => ['delete', $reservation, BookingEndCause::RESERVATION_DELETED],
        };

        $this->authorize($ability, $target);

        return apiResponse(__('Affected activity bookings fetched successfully.'), 200, AffectedBookingsResource::make(
            $bookings->affectedBy($reservation, $cause, $request->validated('stay_ids')),
        ));
    }
}
