<?php

namespace App\Exceptions\Billing;

use App\Exceptions\BillingRuleException;

/** The provider could not be reached, or answered with an error (spec 036). */
class GatewayUnavailable extends BillingRuleException
{
    public function __construct(public readonly string $detail = '')
    {
        parent::__construct(__('billing.payment_provider_unavailable'), 503, 'payment_provider_unavailable');
    }
}
