<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class CustomerPolicy
{
    use HandlesTenantModuleAuthorization;

    /**
     * Determine whether the user can view any customer profiles / directory.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    /**
     * Determine whether the user can view the specific customer profile.
     */
    public function view(User $user, Customer $customer): bool
    {
        return $this->sameTenant($user, $customer);
    }

    /**
     * Determine whether the user can view the customer's financial ledger.
     */
    public function viewLedger(User $user, Customer $customer): bool
    {
        return $this->sameTenant($user, $customer);
    }

    /**
     * Determine whether the user can create a customer.
     * Allowed: OWNER, ADMIN, MANAGING_DIRECTOR, SALES, ACCOUNTS.
     */
    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES', 'ACCOUNTS'], 'manage-customers');
    }

    /**
     * Determine whether the user can update the customer.
     * Allowed: OWNER, ADMIN, MANAGING_DIRECTOR, SALES, ACCOUNTS within the same tenant.
     */
    public function update(User $user, Customer $customer): bool
    {
        return $this->sameTenant($user, $customer)
            && $this->hasModuleRole($user, ['SALES', 'ACCOUNTS'], 'manage-customers');
    }

    /**
     * Determine whether the user can upload/manage customer logos and private documents.
     */
    public function manageDocuments(User $user, Customer $customer): bool
    {
        return $this->update($user, $customer);
    }

    /**
     * Determine whether the user can trigger reorder opportunity checks for the customer.
     */
    public function checkReorder(User $user, Customer $customer): bool
    {
        return $this->update($user, $customer);
    }

    /**
     * Determine whether the user can delete the customer.
     * Allowed ONLY for OWNER, ADMIN, MANAGING_DIRECTOR within the same tenant.
     */
    public function delete(User $user, Customer $customer): bool
    {
        return $this->sameTenant($user, $customer) && $this->isTenantAdmin($user);
    }
}
