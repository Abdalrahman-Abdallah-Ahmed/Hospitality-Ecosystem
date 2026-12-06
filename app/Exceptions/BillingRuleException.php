<?php

namespace App\Exceptions;

/**
 * A billing rule refused the request (spec 034). Like DomainRuleException, plus
 * a `body.reason` a client can act on: `trial_hotel_limit`, `custom_terms`,
 * and any other facts it needs (spec 036: `overdue` totals, `attempt_id`).
 */
class BillingRuleException extends DomainRuleException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(string $message, int $status = 422, public readonly ?string $reason = null, public readonly array $extra = [])
    {
        parent::__construct($message, $status);
    }

    protected function body(): mixed
    {
        return $this->reason ? ['reason' => $this->reason, ...$this->extra] : null;
    }
}
