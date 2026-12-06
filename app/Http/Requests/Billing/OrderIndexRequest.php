<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\Generic\GenericIndexRequest;
use App\Models\Order;

/**
 * The account's orders (spec 034), plus `filter[overdue]=1` for the orders
 * that are overdue (spec 036), which OrderController applies itself.
 */
class OrderIndexRequest extends GenericIndexRequest
{
    protected function modelClass(): string
    {
        return Order::class;
    }

    protected function filterColumns(): array
    {
        return [...parent::filterColumns(), 'overdue'];
    }
}
