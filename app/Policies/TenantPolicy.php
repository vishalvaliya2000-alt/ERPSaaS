<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;

class TenantPolicy
{
    private const ADMIN_ROLES = ['OWNER', 'ADMIN', 'MANAGING_DIRECTOR'];

    /**
     * Determine whether the user can view or update organization settings.
     * Allowed: OWNER, ADMIN, MANAGING_DIRECTOR (or manage-settings) within the same tenant.
     */
    public function manageSettings(User $user, Tenant $tenant): bool
    {
        if (! $this->belongsToTenant($user, $tenant)) {
            return false;
        }

        return $this->hasPrivilegedRole($user, self::ADMIN_ROLES, 'manage-settings');
    }

    /**
     * Determine whether the user can view or manage team members for the organization.
     * Allowed: OWNER, ADMIN, MANAGING_DIRECTOR (or manage-team) within the same tenant.
     */
    public function manageTeam(User $user, Tenant $tenant): bool
    {
        if (! $this->belongsToTenant($user, $tenant)) {
            return false;
        }

        return $this->hasPrivilegedRole($user, self::ADMIN_ROLES, 'manage-team');
    }

    /**
     * Determine whether the user can invite a new member with the specified role.
     * Assigning OWNER is restricted exclusively to existing OWNER users.
     */
    public function inviteRole(User $user, Tenant $tenant, string $targetRole): bool
    {
        if (! $this->manageTeam($user, $tenant)) {
            return false;
        }

        if (strtoupper(trim($targetRole)) === 'OWNER') {
            return $this->isOwner($user);
        }

        return true;
    }

    /**
     * Determine whether the user can remove the target member from the organization.
     * Prevents cross-tenant removal, self-removal, non-OWNER removal of OWNERs,
     * and removing the last OWNER in the tenant.
     */
    public function removeMember(User $user, Tenant $tenant, User $targetUser): bool
    {
        if (! $this->manageTeam($user, $tenant)) {
            return false;
        }

        if (! $this->belongsToTenant($targetUser, $tenant)) {
            return false;
        }

        if ((int) $targetUser->id === (int) $user->id) {
            return false;
        }

        if ($this->isOwner($targetUser)) {
            if (! $this->isOwner($user)) {
                return false;
            }

            $remainingOwners = User::where('tenant_id', $tenant->id)
                ->where('id', '!=', $targetUser->id)
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $member) => $this->isOwner($member))
                ->count();

            if ($remainingOwners < 1) {
                return false;
            }
        }

        return true;
    }

    private function belongsToTenant(User $user, Tenant $tenant): bool
    {
        return ! empty($user->tenant_id) && (int) $user->tenant_id === (int) $tenant->id;
    }

    /**
     * Evaluate Spatie roles/permissions first when Spatie roles are assigned so a stale
     * legacy users.role column cannot bypass Spatie restrictions; fall back to users.role
     * only when no Spatie roles exist on the user.
     *
     * @param  array<int, string>  $allowedRoles
     */
    private function hasPrivilegedRole(User $user, array $allowedRoles, ?string $permission = null): bool
    {
        if ($user->roles()->exists()) {
            if ($user->hasAnyRole($allowedRoles)) {
                return true;
            }

            return $permission !== null && $user->can($permission);
        }

        if ($permission !== null && $user->can($permission)) {
            return true;
        }

        return in_array(strtoupper((string) ($user->role ?? '')), $allowedRoles, true);
    }

    private function isOwner(User $user): bool
    {
        if ($user->roles()->exists()) {
            return $user->hasRole('OWNER');
        }

        return strtoupper((string) ($user->role ?? '')) === 'OWNER';
    }
}
