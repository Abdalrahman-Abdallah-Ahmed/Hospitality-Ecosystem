<?php

namespace App\Enums;

/**
 * What started a gateway payment attempt (spec 036). Only the owner's
 * checkout: the platform never charges on its own.
 */
enum PaymentAttemptTrigger: string
{
    case CHECKOUT = 'checkout';             // the owner, on the provider's page
}
