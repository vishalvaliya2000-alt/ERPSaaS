<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class LeadPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Lead $lead): bool
    {
        return $this->sameTenant($user, $lead);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES']);
    }

    public function update(User $user, Lead $lead): bool
    {
        return $this->sameTenant($user, $lead) && $this->hasModuleRole($user, ['SALES']);
    }

    public function convert(User $user, Lead $lead): bool
    {
        return $this->update($user, $lead);
    }

    public function delete(User $user, Lead $lead): bool
    {
        return $this->sameTenant($user, $lead) && $this->isTenantAdmin($user);
    }
}
