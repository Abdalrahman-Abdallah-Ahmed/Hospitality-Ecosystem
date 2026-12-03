<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An account's credit balance (spec 035): a cache of its ledger, and the row
 * every grant and debit locks, so they are serialised per account.
 *
 * `balance` is the account-scope credits left. It may be negative after an
 * action that was already running finished (FR-014a); `overdraft` is what the
 * next grant repays first. The period key and start drive the 80 % notice.
 */
class CreditBalance extends Model
{
    public const CREATED_AT = null;

    protected $primaryKey = 'hotel_group_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['hotel_group_id'];

    protected $casts = [
        'balance' => 'integer',
        'overdraft' => 'integer',
        'alert_arm' => 'integer',
        'period_started_at' => 'datetime',
    ];

    protected $attributes = [
        'balance' => 0,
        'overdraft' => 0,
        'alert_arm' => 0,
    ];
}
