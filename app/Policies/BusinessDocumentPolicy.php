<?php

namespace App\Policies;

use App\Models\BusinessDocument;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class BusinessDocumentPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, BusinessDocument $document): bool
    {
        return $this->sameTenant($user, $document);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['SALES', 'DISPATCH', 'ACCOUNTS']);
    }

    public function update(User $user, BusinessDocument $document): bool
    {
        return $this->sameTenant($user, $document)
            && $this->hasModuleRole($user, ['SALES', 'DISPATCH', 'ACCOUNTS']);
    }

    public function delete(User $user, BusinessDocument $document): bool
    {
        return $this->sameTenant($user, $document) && $this->isTenantAdmin($user);
    }
}
