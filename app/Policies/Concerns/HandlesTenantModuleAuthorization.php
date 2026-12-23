<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

trait HandlesTenantModuleAuthorization
{
    /**
     * Ensure user is bound to a tenant context.
     */
    protected function hasTenantContext(User $user): bool
    {
        return ! empty($user->tenant_id);
    }

    /**
     * Ensure user and target model belong to the same tenant.
     */
    protected function sameTenant(User $user, Model $model): bool
    {
        if (empty($user->tenant_id) || empty($model->tenant_id)) {
            return false;
        }

        return (int) $user->tenant_id === (int) $model->tenant_id;
    }

    /**
     * Determine whether user holds an administrative role (OWNER, ADMIN, MANAGING_DIRECTOR).
     */
    protected function isTenantAdmin(User $user): bool
    {
        if (! $this->hasTenantContext($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        // Preserve DB column default ('ADMIN') when factory creates a user in-memory without explicit role
        if ($user->role === null && $user->roles->isEmpty() && $user->exists) {
            $dbRole = User::whereKey($user->id)->value('role');
            if ($dbRole !== null && in_array(strtoupper($dbRole), ['ADMIN', 'OWNER', 'MANAGING_DIRECTOR'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether user has tenant admin privileges, an explicit permission, or one of the allowed module roles.
     *
     * @param  array<int, string>  $allowedRoles
     */
    protected function hasModuleRole(User $user, array $allowedRoles, ?string $permission = null): bool
    {
        if (! $this->hasTenantContext($user)) {
            return false;
        }

        if ($this->isTenantAdmin($user)) {
            return true;
        }

        if ($permission !== null && $user->can($permission)) {
            return true;
        }

        $normalized = array_map('strtoupper', $allowedRoles);
        if ($user->hasAnyRole($normalized)) {
            return true;
        }

        return in_array(strtoupper((string) ($user->role ?? '')), $normalized, true);
    }
}
