<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasOpaquePublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transporter extends Model
{
    use BelongsToTenant, HasOpaquePublicId;

    protected $fillable = [
        'tenant_id',
        'transporter_code',
        'transporter_name',
        'transporter_id_gst',
        'pan_number',
        'registration_number',
        'contact_person',
        'phone',
        'email',
        'city',
        'state',
        'branch_address',
        'operating_areas',
        'vehicle_types',
        'bank_name',
        'account_number',
        'ifsc_code',
        'opening_balance',
        'is_active',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function shipments(): HasMany
    {
        return $this->hasMany(CommercialShipment::class, 'transporter_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(TransporterPayment::class, 'transporter_id');
    }
}
