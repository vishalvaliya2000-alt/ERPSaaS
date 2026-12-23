<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class ProductPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->sameTenant($user, $product);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES']);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->sameTenant($user, $product) && $this->hasModuleRole($user, ['SALES']);
    }

    public function manageDocuments(User $user, Product $product): bool
    {
        return $this->sameTenant($user, $product) && $this->hasModuleRole($user, ['SALES', 'DISPATCH']);
    }

    public function delete(User $user, Product $product): bool
    {
        return $this->sameTenant($user, $product) && $this->isTenantAdmin($user);
    }
}
