<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\BookingUpdateKind;
use App\Enums\BookingUpdateOutcome;
use App\Enums\BookingUpdateStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one guest was told about one change to one booking (spec 048). Written
 * only by App\Services\Bookings\BookingUpdates and the job that sends it.
 *
 * A delivery record, not a business one: no soft delete, and the outcome is
 * audited on the booking (`booking.guest_notified`). Ids are ordered by time,
 * so the highest id is the newest.
 */
class BookingUpdate extends Model
{
    use BelongsToHotel, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'booking_id',
        'guest_id',
        'batch_id',
        'kind',
        'status',
        'whatsapp',
        'email',
        'guest_note',
        'previous_schedule',
        'claimed_at',
        'settled_at',
    ];

    protected $casts = [
        'kind' => BookingUpdateKind::class,
        'status' => BookingUpdateStatus::class,
        'whatsapp' => BookingUpdateOutcome::class,
        'email' => BookingUpdateOutcome::class,
        'previous_schedule' => 'array',
        'claimed_at' => 'datetime',
        'settled_at' => 'datetime',
    ];

    /**
     * Why nobody could tell the guest, or null unless that is so.
     */
    public function reason(): ?string
    {
        if ($this->status !== BookingUpdateStatus::NOT_TOLD) {
            return null;
        }

        $outcomes = [$this->whatsapp, $this->email];

        return match (true) {
            in_array(BookingUpdateOutcome::FAILED, $outcomes, true) => 'send_failed',
            $outcomes === [BookingUpdateOutcome::OFF, BookingUpdateOutcome::OFF] => 'channels_off',
            $this->whatsapp === BookingUpdateOutcome::WINDOW_CLOSED => 'window_closed',
            default => 'no_contact',
        };
    }
}
