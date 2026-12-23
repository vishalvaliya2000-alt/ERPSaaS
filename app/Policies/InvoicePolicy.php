<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class InvoicePolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->sameTenant($user, $invoice);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['ACCOUNTS'], 'manage-invoices');
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $this->sameTenant($user, $invoice)
            && $this->hasModuleRole($user, ['ACCOUNTS'], 'manage-invoices');
    }

    public function recordReceipt(User $user, ?Invoice $invoice = null): bool
    {
        if ($invoice !== null && ! $this->sameTenant($user, $invoice)) {
            return false;
        }

        return $this->hasModuleRole($user, ['ACCOUNTS'], 'manage-invoices');
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $this->sameTenant($user, $invoice) && $this->isTenantAdmin($user);
    }
}
