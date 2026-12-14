<?php

namespace App\Ai\Tools\Contracts;

/**
 * What a write tool does, in the words a reply would use to say it was done
 * (spec 042, research R7). The claimed-action guard matches a reply's
 * "I've booked…" to a tool of the same kind that succeeded in the turn.
 */
enum ActionKind: string
{
    case BOOKING = 'booking';
    case CANCELLATION = 'cancellation';
    case REQUEST = 'request';
    case ROOM_CHANGE = 'room_change';
    case ESCALATION = 'escalation';
    case MESSAGE = 'message';
    case UPDATE = 'update';
}
