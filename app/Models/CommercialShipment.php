<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasOpaquePublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

class CommercialShipment extends Model
{
    use BelongsToTenant, HasOpaquePublicId;

    protected $fillable = [
        'tenant_id',
        'shipment_number',
        'sales_order_id',
        'shipment_date',
        'transporter',
        'transporter_id',
        'lr_number',
        'vehicle_number',
        'destination',
        'delivery_type',
        'freight_payment_type',
        'freight_amount',
        'status',
        'expected_delivery_date',
        'actual_delivery_date',
        'notes',
        'proof_document_url',
    ];

    protected $casts = [
        'shipment_date' => 'datetime',
        'expected_delivery_date' => 'datetime',
        'actual_delivery_date' => 'datetime',
        'freight_amount' => 'decimal:2',
    ];

    protected $appends = [
        'shipment_date_formatted',
    ];

    public function getShipmentDateFormattedAttribute(): string
    {
        return $this->shipment_date ? $this->shipment_date->format('Y-m-d') : '';
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function transporterAccount(): BelongsTo
    {
        return $this->belongsTo(Transporter::class, 'transporter_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(TransporterPayment::class, 'commercial_shipment_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CommercialShipmentItem::class, 'commercial_shipment_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'commercial_shipment_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(BusinessDocument::class, 'commercial_shipment_id');
    }

    public function lrDocument(): HasOne
    {
        return $this->hasOne(BusinessDocument::class, 'commercial_shipment_id')
            ->ofMany(['id' => 'max'], function ($q) {
                $q->where('document_type', 'LR');
            });
    }

    public function getDistinctOrders(): Collection
    {
        return $this->items
            ->map(fn ($it) => $it->salesOrderItem?->salesOrder)
            ->filter()
            ->unique('id');
    }

    public function getPoNumbersAttribute(): string
    {
        $orders = $this->getDistinctOrders();
        if ($orders->isNotEmpty()) {
            return $orders->pluck('order_number')->join(', ');
        }

        return $this->salesOrder?->order_number ?? '—';
    }

    public function getCustomerNamesAttribute(): string
    {
        $orders = $this->getDistinctOrders();
        if ($orders->isNotEmpty()) {
            return $orders->map(fn ($o) => $o->customer?->company_name)->filter()->unique()->join(', ');
        }

        return $this->salesOrder?->customer?->company_name ?? '—';
    }

    public function getMaterialValueAttribute(): float
    {
        return (float) $this->items->sum('total_value');
    }

    public function getTotalConsignmentValueAttribute(): float
    {
        $matVal = $this->material_value;
        if ($this->freight_payment_type === 'PAID' && $this->freight_amount > 0) {
            return $matVal + (float) $this->freight_amount;
        }

        return $matVal;
    }

    public function getInvoicedMaterialAmountAttribute(): float
    {
        if ($this->relationLoaded('invoices')) {
            return (float) $this->invoices->sum('material_subtotal');
        }

        return (float) $this->invoices()->sum('material_subtotal');
    }

    public function getRemainingInvoicableMaterialAmountAttribute(): float
    {
        $matVal = $this->material_value;
        $invoiced = $this->invoiced_material_amount;

        return max(0, $matVal - $invoiced);
    }

    public function isFullyInvoiced(): bool
    {
        return $this->remaining_invoicable_material_amount <= 0 && $this->material_value > 0;
    }

    public function getLrUrlAttribute(): ?string
    {
        $hasLr = ! empty($this->proof_document_url)
            || ($this->relationLoaded('lrDocument') ? $this->lrDocument !== null : $this->lrDocument()->exists());

        if (! $hasLr) {
            return null;
        }

        if (Route::has('shipments.lr')) {
            return route('shipments.lr', $this);
        }

        $lrDoc = $this->relationLoaded('lrDocument') ? $this->lrDocument : $this->lrDocument()->first();
        if ($lrDoc) {
            return route('documents.preview', $lrDoc);
        }

        return null;
    }
}
