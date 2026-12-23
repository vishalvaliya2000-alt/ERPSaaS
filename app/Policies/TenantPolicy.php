<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class TenantPolicy
{
    use HandlesTenantModuleAuthorization;

    /**
     * Any authenticated member of the tenant can view tenant identity / logo.
     */
    public function view(User $user, Tenant $tenant): bool
    {
        if (empty($user->tenant_id) || empty($tenant->id)) {
            return false;
        }

        return (int) $user->tenant_id === (int) $tenant->id;
    }

    /**
     * Only OWNER, ADMIN, or MANAGING_DIRECTOR of the tenant can manage organization settings.
     */
    public function manage(User $user, Tenant $tenant): bool
    {
        return $this->view($user, $tenant) && $this->isTenantAdmin($user);
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }

    public function manageTeam(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }
}
