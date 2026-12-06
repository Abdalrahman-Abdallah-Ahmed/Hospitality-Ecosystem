<?php

namespace App\Exceptions\Billing;

use App\Exceptions\DomainRuleException;

/**
 * An order that can take no payment (spec 034, R4): already paid under
 * another reference, voided, or an adjustment. `409`, as before; its own
 * class so a gateway success for such an order is told apart from any other
 * refusal (spec 036: a duplicate payment to refund).
 */
class OrderNotPayable extends DomainRuleException
{
    public static function alreadyPaid(): self
    {
        return new self(__('billing.already_paid'), 409);
    }

    public static function voided(): self
    {
        return new self(__('billing.voided'), 409);
    }
}
