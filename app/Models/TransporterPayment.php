<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasOpaquePublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransporterPayment extends Model
{
    use BelongsToTenant, HasOpaquePublicId;

    public const TYPE_PAYMENT = 'PAYMENT';

    public const TYPE_ADJUSTMENT = 'ADJUSTMENT';

    protected $fillable = [
        'tenant_id',
        'transporter_id',
        'commercial_shipment_id',
        'entry_type',
        'payment_date',
        'amount',
        'payment_mode',
        'reference_number',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function transporter(): BelongsTo
    {
        return $this->belongsTo(Transporter::class, 'transporter_id');
    }

    public function commercialShipment(): BelongsTo
    {
        return $this->belongsTo(CommercialShipment::class, 'commercial_shipment_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(CommercialShipment::class, 'commercial_shipment_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
