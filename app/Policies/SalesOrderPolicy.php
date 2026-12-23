<?php

namespace App\Policies;

use App\Models\SalesOrder;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class SalesOrderPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, SalesOrder $order): bool
    {
        return $this->sameTenant($user, $order);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES']);
    }

    public function update(User $user, SalesOrder $order): bool
    {
        return $this->sameTenant($user, $order) && $this->hasModuleRole($user, ['SALES']);
    }

    public function recordAdvance(User $user, SalesOrder $order): bool
    {
        return $this->sameTenant($user, $order) && $this->hasModuleRole($user, ['SALES', 'ACCOUNTS']);
    }

    public function delete(User $user, SalesOrder $order): bool
    {
        return $this->sameTenant($user, $order) && $this->isTenantAdmin($user);
    }
}
