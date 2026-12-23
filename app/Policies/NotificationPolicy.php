<?php

namespace App\Policies;

use App\Models\Notification;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class NotificationPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Notification $notification): bool
    {
        if (! $this->sameTenant($user, $notification)) {
            return false;
        }

        return $notification->user_id === null || (int) $notification->user_id === (int) $user->id;
    }

    public function update(User $user, Notification $notification): bool
    {
        return $this->view($user, $notification);
    }
}
