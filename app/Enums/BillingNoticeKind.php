<?php

namespace App\Enums;

/** The billing-standing notices sent to an account's owner and admins (spec 036). */
enum BillingNoticeKind: string
{
    case GRACE_STARTED = 'grace_started';
    case GRACE_REMINDER = 'grace_reminder';
    case SUSPENDED = 'suspended';
    case EXPIRY_REMINDER = 'expiry_reminder';
    case EXPIRED = 'expired';
    case RESTORED = 'restored';
}
