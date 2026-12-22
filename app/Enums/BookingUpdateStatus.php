<?php

namespace App\Enums;

/**
 * Whether the guest was told about one change to their booking (spec 048).
 */
enum BookingUpdateStatus: string
{
    case PENDING = 'pending';         // recorded, not yet taken by a worker
    case SENDING = 'sending';         // a worker's claim on it
    case TOLD = 'told';               // at least one channel reached the guest
    case NOT_TOLD = 'not_told';
    case SUPERSEDED = 'superseded';   // a newer change replaced it before it was sent
}
