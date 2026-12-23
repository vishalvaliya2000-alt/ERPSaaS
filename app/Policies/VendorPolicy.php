<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Vendor;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class VendorPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Vendor $vendor): bool
    {
        return $this->sameTenant($user, $vendor);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['ACCOUNTS']);
    }

    public function update(User $user, Vendor $vendor): bool
    {
        return $this->sameTenant($user, $vendor) && $this->hasModuleRole($user, ['ACCOUNTS']);
    }

    public function delete(User $user, Vendor $vendor): bool
    {
        return $this->sameTenant($user, $vendor) && $this->isTenantAdmin($user);
    }
}
