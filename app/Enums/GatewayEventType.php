<?php

namespace App\Enums;

/** A provider event, normalized by its gateway driver (spec 036). */
enum GatewayEventType: string
{
    case PAYMENT_SUCCEEDED = 'payment_succeeded';
    case PAYMENT_FAILED = 'payment_failed';
    case CHECKOUT_EXPIRED = 'checkout_expired';
    case REFUNDED = 'refunded';
    case DISPUTED = 'disputed';
    case OTHER = 'other';
}
