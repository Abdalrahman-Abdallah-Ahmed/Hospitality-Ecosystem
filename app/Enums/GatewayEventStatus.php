<?php

namespace App\Enums;

/** What became of a stored gateway event (spec 036). */
enum GatewayEventStatus: string
{
    case RECEIVED = 'received';     // stored, waiting for its job
    case PROCESSED = 'processed';
    case UNMATCHED = 'unmatched';   // names no order of ours
    case MISMATCH = 'mismatch';     // amount or currency differs from the order
    case IGNORED = 'ignored';       // a type the platform does not act on
    case FAILED = 'failed';         // processing kept throwing
}
