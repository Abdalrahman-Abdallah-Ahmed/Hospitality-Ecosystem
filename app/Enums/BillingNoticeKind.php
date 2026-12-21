<?php

namespace App\Enums;

/**
 * The billing-standing notices sent to an account's owner and admins (spec
 * 036), the move to the Free plan (spec 044) and the plans an account outgrew
 * (spec 045).
 */
enum BillingNoticeKind: string
{
    case GRACE_STARTED = 'grace_started';
    case GRACE_REMINDER = 'grace_reminder';
    case SUSPENDED = 'suspended';
    case EXPIRY_REMINDER = 'expiry_reminder';
    case EXPIRED = 'expired';
    case RESTORED = 'restored';
    case MOVED_TO_FREE = 'moved_to_free';

    // Spec 045: a plan the account has outgrown. Both carry the breach.
    case CHANGE_DROPPED = 'change_dropped';
    case FREE_NOT_FITTING = 'free_not_fitting';
}
