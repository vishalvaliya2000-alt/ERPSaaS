<?php

namespace App\Policies;

use App\Models\FollowupTask;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class FollowupTaskPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, FollowupTask $task): bool
    {
        return $this->sameTenant($user, $task);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES', 'DISPATCH', 'ACCOUNTS']);
    }

    public function update(User $user, FollowupTask $task): bool
    {
        return $this->sameTenant($user, $task)
            && $this->hasModuleRole($user, ['SALES', 'DISPATCH', 'ACCOUNTS']);
    }

    public function complete(User $user, FollowupTask $task): bool
    {
        return $this->update($user, $task);
    }

    public function delete(User $user, FollowupTask $task): bool
    {
        return $this->sameTenant($user, $task) && $this->isTenantAdmin($user);
    }
}
