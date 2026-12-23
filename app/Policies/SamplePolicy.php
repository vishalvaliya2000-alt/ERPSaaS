<?php

namespace App\Policies;

use App\Models\Sample;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class SamplePolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Sample $sample): bool
    {
        return $this->sameTenant($user, $sample);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES']);
    }

    public function update(User $user, Sample $sample): bool
    {
        return $this->sameTenant($user, $sample) && $this->hasModuleRole($user, ['SALES']);
    }

    public function delete(User $user, Sample $sample): bool
    {
        return $this->sameTenant($user, $sample) && $this->isTenantAdmin($user);
    }
}
