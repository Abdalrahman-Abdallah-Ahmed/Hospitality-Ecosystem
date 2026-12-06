<?php

namespace App\Enums;

/** How a payment reached the platform (spec 036). */
enum PaymentMethodKind: string
{
    case GATEWAY = 'gateway';
    case BANK_TRANSFER = 'bank_transfer';
    case CASH = 'cash';
    case CHEQUE = 'cheque';
    case OTHER = 'other';

    /**
     * The methods a super admin may record by hand. A gateway payment only
     * ever comes from the gateway.
     *
     * @return list<self>
     */
    public static function manualCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $case) => $case !== self::GATEWAY));
    }
}
