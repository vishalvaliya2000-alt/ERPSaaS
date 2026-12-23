<?php

namespace App\Policies;

use App\Models\Transporter;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class TransporterPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, Transporter $transporter): bool
    {
        return $this->sameTenant($user, $transporter);
    }

    public function viewLedger(User $user, Transporter $transporter): bool
    {
        return $this->sameTenant($user, $transporter);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['DISPATCH']);
    }

    public function update(User $user, Transporter $transporter): bool
    {
        return $this->sameTenant($user, $transporter) && $this->hasModuleRole($user, ['DISPATCH']);
    }

    public function recordPayment(User $user, Transporter $transporter): bool
    {
        return $this->sameTenant($user, $transporter)
            && $this->hasModuleRole($user, ['DISPATCH', 'ACCOUNTS'], 'manage-invoices');
    }

    public function delete(User $user, Transporter $transporter): bool
    {
        return $this->sameTenant($user, $transporter) && $this->isTenantAdmin($user);
    }
}
