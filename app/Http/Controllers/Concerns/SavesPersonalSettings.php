<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use App\Services\Superadmin\Concerns\AppliesAuditedChanges;
use App\Support\Audit\EventLogger;

/**
 * Saves a user's own settings and records what changed, for the hotel route
 * and the super admin one (spec 039, spec 053).
 */
trait SavesPersonalSettings
{
    use AppliesAuditedChanges;

    private function saveOwnSettings(User $user): void
    {
        // The attributes are already set on the user: none is fillable.
        if ($changes = $this->applyChanges($user, [])) {
            EventLogger::record($user, 'settings_updated', changes: $changes, context: ['level' => 'personal']);
        }
    }
}
