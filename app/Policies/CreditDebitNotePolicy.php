<?php

namespace App\Policies;

use App\Models\CreditDebitNote;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class CreditDebitNotePolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, CreditDebitNote $creditDebitNote): bool
    {
        return $this->sameTenant($user, $creditDebitNote);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['ACCOUNTS'], 'manage-invoices');
    }

    public function update(User $user, CreditDebitNote $creditDebitNote): bool
    {
        return $this->sameTenant($user, $creditDebitNote)
            && $this->hasModuleRole($user, ['ACCOUNTS'], 'manage-invoices');
    }

    public function cancel(User $user, CreditDebitNote $creditDebitNote): bool
    {
        return $this->update($user, $creditDebitNote);
    }

    public function delete(User $user, CreditDebitNote $creditDebitNote): bool
    {
        return $this->sameTenant($user, $creditDebitNote) && $this->isTenantAdmin($user);
    }
}
