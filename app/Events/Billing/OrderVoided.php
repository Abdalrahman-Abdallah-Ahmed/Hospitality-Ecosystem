<?php

namespace App\Events\Billing;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An order was voided by an adjustment, inside the void's transaction. Spec
 * 036 lifts grace or billing suspension when it was the last overdue order.
 */
class OrderVoided
{
    use Dispatchable;

    public function __construct(public readonly Order $order) {}
}
