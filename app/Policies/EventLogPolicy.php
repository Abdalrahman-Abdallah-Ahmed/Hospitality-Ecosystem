<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\EventLog;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

class EventLogPolicy
{
    use ChecksPermissions;

    /**
     * Determine whether the user can read the audit trail.
     */
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::HISTORY_VIEW);
    }

    /**
     * The hotel-wide log (spec 050). Admins only, with no permission of its
     * own, like users and staff roles: it shows security events and staff IP
     * addresses, so a staff role must not be able to grant it.
     */
    public function browse(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, EventLog $eventLog): bool
    {
        return $this->allows($user, Permission::HISTORY_VIEW, $eventLog);
    }

    // The event log has no write API — it is populated only by RecordsEvents.
    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EventLog $eventLog): bool
    {
        return false;
    }

    public function delete(User $user, EventLog $eventLog): bool
    {
        return false;
    }

    public function restore(User $user, EventLog $eventLog): bool
    {
        return false;
    }

    public function forceDelete(User $user, EventLog $eventLog): bool
    {
        return false;
    }
}
