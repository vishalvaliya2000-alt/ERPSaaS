<?php

namespace App\Policies;

use App\Models\CommercialShipment;
use App\Models\User;
use App\Policies\Concerns\HandlesTenantModuleAuthorization;

class CommercialShipmentPolicy
{
    use HandlesTenantModuleAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasTenantContext($user);
    }

    public function view(User $user, CommercialShipment $shipment): bool
    {
        return $this->sameTenant($user, $shipment);
    }

    public function create(User $user): bool
    {
        return $this->hasModuleRole($user, ['DISPATCH'], 'manage-shipments');
    }

    public function update(User $user, CommercialShipment $shipment): bool
    {
        return $this->sameTenant($user, $shipment)
            && $this->hasModuleRole($user, ['DISPATCH'], 'manage-shipments');
    }

    public function delete(User $user, CommercialShipment $shipment): bool
    {
        return $this->sameTenant($user, $shipment) && $this->isTenantAdmin($user);
    }
}
