<?php

namespace App\Listeners;

use Laravel\Sanctum\Events\TokenAuthenticated;

/**
 * The IP a session was last used from (spec 039, FR-035). Filled, not saved:
 * Sanctum saves `last_used_at` right after this event, in the same query.
 */
class RecordTokenIp
{
    public function handle(TokenAuthenticated $event): void
    {
        $event->token->forceFill(['last_ip' => request()->ip()]);
    }
}
