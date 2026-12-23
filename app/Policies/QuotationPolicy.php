<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class QuotationPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Quotation $quotation): bool
    {
        return $this->sameTenant($user, $quotation);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES']);
    }

    public function update(User $user, Quotation $quotation): bool
    {
        return $this->sameTenant($user, $quotation) && $this->hasModuleRole($user, ['SALES']);
    }

    public function convert(User $user, Quotation $quotation): bool
    {
        return $this->update($user, $quotation);
    }

    public function delete(User $user, Quotation $quotation): bool
    {
        return $this->sameTenant($user, $quotation) && $this->isTenantAdmin($user);
    }
}
