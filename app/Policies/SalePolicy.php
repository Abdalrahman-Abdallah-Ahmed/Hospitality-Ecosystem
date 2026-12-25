<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Sale;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;

class SalePolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::SALES_VIEW);
    }

    public function view(User $user, Sale $sale): bool
    {
        return $this->allows($user, Permission::SALES_VIEW, $sale);
    }

    /**
     * By hand, from a booking or by import.
     */
    public function create(User $user): bool
    {
        return $this->allows($user, Permission::SALES_ADD);
    }

    public function void(User $user, Sale $sale): bool
    {
        return $this->allows($user, Permission::SALES_VOID, $sale);
    }

    // A sale is voided, never changed or removed, whatever a role grants.
    public function update(User $user, Sale $sale): bool
    {
        return false;
    }

    public function delete(User $user, Sale $sale): bool
    {
        return false;
    }

    public function restore(User $user, Sale $sale): bool
    {
        return false;
    }

    public function forceDelete(User $user, Sale $sale): bool
    {
        return false;
    }
}
