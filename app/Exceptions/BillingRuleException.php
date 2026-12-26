<?php

namespace App\Exceptions;

/**
 * A billing rule refused the request (spec 034). Its
 * `body.reason` says what a client can act on: `trial_hotel_limit`, `custom_terms`,
 * and any other facts it needs (spec 036: `overdue` totals, `attempt_id`).
 */
class BillingRuleException extends DomainRuleException {}
