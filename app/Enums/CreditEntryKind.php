<?php

namespace App\Enums;

/**
 * One line of the credit ledger (spec 035). Grants add, the rest take away.
 * A repayment moves a new grant's credits onto an earlier overdraft: it draws
 * from the grant but does not change the balance, which the overdraft debit
 * already lowered.
 */
enum CreditEntryKind: string
{
    case GRANT = 'grant';
    case DEBIT = 'debit';
    case EXPIRY = 'expiry';
    case REPAYMENT = 'repayment';
    case ADJUSTMENT_GRANT = 'adjustment_grant';
    case ADJUSTMENT_DEBIT = 'adjustment_debit';
}
