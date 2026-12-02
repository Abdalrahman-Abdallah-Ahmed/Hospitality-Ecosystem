<?php

namespace App\Exceptions;

/**
 * A billing rule refused the request (spec 034). Like DomainRuleException, plus
 * a `body.reason` a client can act on: `trial_hotel_limit`, `custom_terms`.
 */
class BillingRuleException extends DomainRuleException
{
    public function __construct(string $message, int $status = 422, public readonly ?string $reason = null)
    {
        parent::__construct($message, $status);
    }

    protected function body(): mixed
    {
        return $this->reason ? ['reason' => $this->reason] : null;
    }
}
