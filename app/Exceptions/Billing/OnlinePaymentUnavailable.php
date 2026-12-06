<?php

namespace App\Exceptions\Billing;

use App\Exceptions\BillingRuleException;

/** No payment provider is configured, so nothing can be paid online (spec 036, D26). */
class OnlinePaymentUnavailable extends BillingRuleException
{
    public function __construct()
    {
        parent::__construct(__('billing.online_payment_unavailable'), 422, 'online_payment_unavailable');
    }
}
