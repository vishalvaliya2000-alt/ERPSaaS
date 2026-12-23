<?php

namespace App\Policies;

use App\Models\ProductionBatch;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class ProductionBatchPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, ProductionBatch $batch): bool
    {
        return $this->sameTenant($user, $batch);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['DISPATCH']);
    }

    public function update(User $user, ProductionBatch $batch): bool
    {
        return $this->sameTenant($user, $batch) && $this->hasModuleRole($user, ['DISPATCH']);
    }

    public function delete(User $user, ProductionBatch $batch): bool
    {
        return $this->sameTenant($user, $batch) && $this->isTenantAdmin($user);
    }
}
