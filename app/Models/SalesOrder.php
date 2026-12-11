<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Scopes\TenantScope;
use App\Services\TenantSequenceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrder extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'order_number',
        'po_number',
        'po_date',
        'customer_id',
        'order_date',
        'expected_dispatch_date',
        'actual_dispatch_date',
        'subtotal',
        'tax_amount',
        'total_amount',
        'advance_required',
        'advance_received',
        'balance_amount',
        'payment_terms',
        'status',
        'revision_number',
        'last_revised_at',
        'last_revision_reason',
        'notes',
    ];

    protected $casts = [
        'order_date' => 'datetime',
        'po_date' => 'datetime',
        'expected_dispatch_date' => 'datetime',
        'actual_dispatch_date' => 'datetime',
        'last_revised_at' => 'datetime',
        'revision_number' => 'integer',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'advance_required' => 'decimal:2',
        'advance_received' => 'decimal:2',
        'balance_amount' => 'decimal:2',
    ];

    protected $appends = [
        'order_date_formatted',
    ];

    public function getOrderDateFormattedAttribute(): string
    {
        return $this->order_date ? $this->order_date->format('Y-m-d') : '';
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'sales_order_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SalesOrderRevision::class, 'sales_order_id')->orderByDesc('revision_number');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(BusinessDocument::class, 'sales_order_id');
    }

    public function poDocument(): HasOne
    {
        return $this->hasOne(BusinessDocument::class, 'sales_order_id')
            ->ofMany(['id' => 'max'], function ($q) {
                $q->where('document_type', 'PO');
            });
    }

    public function createRevisionSnapshot(string $reason, ?string $revisedByName = null, ?int $revisedByUserId = null): SalesOrderRevision
    {
        $this->loadMissing(['customer', 'items.product']);

        $itemsSnapshot = $this->items->map(function ($item) {
            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product?->product_name ?? 'Unknown Product',
                'product_code' => $item->product?->product_code ?? '',
                'order_qty' => (float) $item->order_qty,
                'rate' => (float) $item->rate,
                'order_value' => (float) $item->order_value,
                'shipped_qty' => (float) $item->shipped_qty,
                'balance_qty' => (float) $item->balance_qty,
                'status' => $item->status,
            ];
        })->toArray();

        $snapshotData = [
            'order_number' => $this->order_number,
            'po_number' => $this->po_number,
            'po_date' => $this->po_date?->format('Y-m-d H:i:s'),
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer?->company_name ?? 'N/A',
            'order_date' => $this->order_date?->format('Y-m-d H:i:s'),
            'subtotal' => (float) $this->subtotal,
            'tax_amount' => (float) $this->tax_amount,
            'total_amount' => (float) $this->total_amount,
            'payment_terms' => $this->payment_terms,
            'status' => $this->status,
            'notes' => $this->notes,
            'total_qty' => (float) $this->items->sum('order_qty'),
            'items' => $itemsSnapshot,
        ];

        $currentRev = (int) ($this->revision_number ?? 0);

        $revision = SalesOrderRevision::create([
            'tenant_id' => $this->tenant_id,
            'sales_order_id' => $this->id,
            'revision_number' => $currentRev,
            'revision_reason' => $reason,
            'revised_by_user_id' => $revisedByUserId,
            'revised_by_name' => $revisedByName ?? 'User',
            'snapshot' => $snapshotData,
        ]);

        $this->update([
            'revision_number' => $currentRev + 1,
            'last_revised_at' => now(),
            'last_revision_reason' => $reason,
        ]);

        return $revision;
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(CommercialShipment::class, 'sales_order_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'sales_order_id');
    }

    public function paymentReceipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class, 'sales_order_id')->orderByDesc('receipt_date');
    }

    public function advanceReceipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class, 'sales_order_id')
            ->where('receipt_type', 'PO_ADVANCE')
            ->orderByDesc('receipt_date');
    }

    /**
     * Unadjusted advance available for offset against future invoices.
     */
    public function unadjustedAdvanceAmount(): float
    {
        if ($this->relationLoaded('paymentReceipts')) {
            $alreadyAdjusted = (float) $this->paymentReceipts
                ->where('payment_mode', 'ADVANCE_OFFSET')
                ->sum('amount_received');
        } else {
            $alreadyAdjusted = (float) $this->paymentReceipts()
                ->where('payment_mode', 'ADVANCE_OFFSET')
                ->sum('amount_received');
        }

        $unadjusted = (float) $this->advance_received - $alreadyAdjusted;

        return max(0, $unadjusted);
    }

    /**
     * Atomically record an advance payment against this sales order under row lock.
     */
    public function recordAdvance(float $amount, string $paymentMode, ?string $refNumber = null, ?string $remarks = null, $receiptDate = null): PaymentReceipt
    {
        $execute = function () use ($amount, $paymentMode, $refNumber, $remarks, $receiptDate): PaymentReceipt {
            $lockedOrder = static::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $this->tenant_id)
                ->where('id', $this->id)
                ->lockForUpdate()
                ->firstOrFail();

            $remainingContractBalance = max(0.0, (float) $lockedOrder->total_amount - (float) $lockedOrder->advance_received);
            if ($amount > ($remainingContractBalance + 0.01)) {
                throw ValidationException::withMessages([
                    'amount_received' => ["Advance amount exceeds remaining contract balance ({$remainingContractBalance}) on PO {$lockedOrder->order_number}."],
                ]);
            }

            $date = $receiptDate ? Carbon::parse($receiptDate) : Carbon::now();
            $receiptNumber = TenantSequenceService::nextNumber(
                (int) $lockedOrder->tenant_id,
                'payment_receipts',
                'receipt_number',
                'ADV-'.$date->format('Ymd'),
                3
            );

            $receipt = PaymentReceipt::create([
                'tenant_id' => $lockedOrder->tenant_id,
                'receipt_number' => $receiptNumber,
                'sales_order_id' => $lockedOrder->id,
                'invoice_id' => null,
                'receipt_type' => 'PO_ADVANCE',
                'customer_id' => $lockedOrder->customer_id,
                'receipt_date' => $date,
                'amount_received' => $amount,
                'payment_mode' => $paymentMode,
                'reference_number' => $refNumber,
                'remarks' => $remarks ?: "Advance received against PO #{$lockedOrder->order_number}",
            ]);

            $newAdvance = round((float) $lockedOrder->advance_received + $amount, 2);
            $newBalance = max(0, round((float) $lockedOrder->total_amount - $newAdvance, 2));

            $updates = [
                'advance_received' => $newAdvance,
                'balance_amount' => $newBalance,
            ];

            if ($lockedOrder->status === 'ADVANCE_PENDING') {
                $required = (float) $lockedOrder->advance_required;
                if ($required <= 0 || $newAdvance >= $required) {
                    $updates['status'] = 'CONFIRMED';
                }
            }

            $lockedOrder->update($updates);
            $this->setRawAttributes($lockedOrder->getAttributes());

            ActivityLog::create([
                'tenant_id' => $lockedOrder->tenant_id,
                'customer_id' => $lockedOrder->customer_id,
                'activity_type' => 'PAYMENT',
                'title' => 'Advance Received ('.formatINR($amount).')',
                'description' => "Received {$paymentMode} (Ref: {$refNumber}) against PO {$lockedOrder->order_number}.",
                'occurred_at' => $date,
            ]);

            return $receipt;
        };

        if (DB::transactionLevel() > 0) {
            return $execute();
        }

        return DB::transaction($execute);
    }

    public function totalOrderedQty(): float
    {
        return (float) $this->items()->sum('order_qty');
    }

    public function totalShippedQty(): float
    {
        return (float) $this->items()->sum('shipped_qty');
    }

    public function totalBalanceQty(): float
    {
        return (float) $this->items()->sum('balance_qty');
    }

    public function isFullyDelivered(): bool
    {
        return $this->totalBalanceQty() <= 0;
    }

    public function totalInvoicedAmount(): float
    {
        $invoices = $this->relationLoaded('invoices')
            ? $this->invoices
            : $this->invoices()->get(['id', 'sales_order_id', 'material_subtotal', 'subtotal']);

        $sum = $invoices->sum(function ($invoice) {
            $mat = (float) ($invoice->material_subtotal ?? 0);

            return $mat > 0 ? $mat : (float) ($invoice->subtotal ?? 0);
        });

        return round((float) $sum, 2);
    }

    public function remainingInvoicableAmount(): float
    {
        $orderCapacity = (float) ($this->subtotal > 0 ? $this->subtotal : $this->total_amount);

        return max(0.0, round($orderCapacity - $this->totalInvoicedAmount(), 2));
    }

    public function isFullyInvoiced(): bool
    {
        return $this->remainingInvoicableAmount() <= 0 && $this->total_amount > 0;
    }
}
