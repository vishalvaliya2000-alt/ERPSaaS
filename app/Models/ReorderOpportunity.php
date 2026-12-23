<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasOpaquePublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReorderOpportunity extends Model
{
    use BelongsToTenant, HasOpaquePublicId;

    public const STATUS_OPEN = 'OPEN';

    public const STATUS_FULFILLED = 'FULFILLED';

    public const STATUS_DISMISSED = 'DISMISSED';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'product_id',
        'sales_order_id',
        'assigned_user_id',
        'ordered_qty',
        'supplied_qty',
        'remaining_qty',
        'fulfillment_pct',
        'threshold_pct',
        'unit_price',
        'currency',
        'unit',
        'status',
        'dedup_key',
        'last_notified_at',
    ];

    protected $casts = [
        'ordered_qty' => 'decimal:2',
        'supplied_qty' => 'decimal:2',
        'remaining_qty' => 'decimal:2',
        'fulfillment_pct' => 'decimal:2',
        'threshold_pct' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'last_notified_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
