<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Services\DashboardAnalyticsService;
use App\Services\DocumentTransactionService;
use App\Services\TenantSequenceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    protected DocumentTransactionService $documentService;

    public function __construct(DocumentTransactionService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function index(Request $request)
    {
        $this->requireTenantContext();

        $search = trim((string) $request->query('q', ''));

        $invoiceSummaries = Invoice::with('creditDebitNotes')
            ->get(['id', 'status', 'total_amount', 'amount_received', 'due_date']);

        $allInvoicesCount = $invoiceSummaries->count();
        $totalBilled = $invoiceSummaries->sum('total_amount');
        $totalReceived = $invoiceSummaries->sum('amount_received');
        $totalOutstanding = $invoiceSummaries->sum(fn ($i) => $i->adjusted_balance_due);
        $pendingCount = $invoiceSummaries->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0)->count();
        $unpaidCount = $pendingCount;
        $overdueCount = $invoiceSummaries->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0 && $i->due_date && $i->due_date->isPast())->count();
        $paidCount = $invoiceSummaries->filter(fn ($i) => $i->status === 'PAID' || $i->is_settled)->count();

        $invoicesQuery = Invoice::with([
            'customer',
            'salesOrder.shipments.items.salesOrderItem.salesOrder',
            'commercialShipment.items.salesOrderItem.salesOrder',
            'receipts',
            'creditDebitNotes',
            'items.product',
            'items.salesOrder',
            'invoiceDocument.activeVersion',
            'documents.activeVersion',
        ])->orderByDesc('invoice_date');

        if ($search !== '') {
            $invoicesQuery->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('linked_po_numbers', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('company_name', 'like', "%{$search}%"));
            });
        }

        $invoices = $invoicesQuery->paginate(25)->withQueryString();

        $receiptsCount = PaymentReceipt::count();
        $bankCreditsCount = PaymentReceipt::where('payment_mode', '!=', 'ADVANCE_OFFSET')->count();
        $advanceOffsetsCount = PaymentReceipt::where('payment_mode', 'ADVANCE_OFFSET')->count();
        $receipts = PaymentReceipt::with(['customer', 'invoice'])
            ->orderByDesc('receipt_date')
            ->paginate(20, ['*'], 'receipts_page')
            ->withQueryString();

        $customers = Customer::orderBy('company_name')->get();
        $products = Product::orderBy('product_name')->get();

        // Load sales orders once and reuse for both open-order dropdown and per-customer data map
        $allOrders = SalesOrder::with(['customer', 'invoices', 'paymentReceipts'])
            ->orderByDesc('order_date')
            ->get();

        $orders = $allOrders->filter(function ($o) {
            return $o->remainingInvoicableAmount() > 0;
        });

        // Shipments that have un-invoiced balance remaining
        $shipments = CommercialShipment::with([
            'salesOrder.customer',
            'items.salesOrderItem.product',
            'items.salesOrderItem.salesOrder',
            'items.invoiceItems',
            'invoices',
        ])
            ->orderByDesc('shipment_date')
            ->get()
            ->filter(function ($s) {
                return $s->remaining_invoicable_material_amount > 0;
            });

        $shipmentOptions = [];
        foreach ($shipments as $s) {
            $distinctOrders = $s->getDistinctOrders();
            $firstCust = $s->salesOrder?->customer ?? $distinctOrders->first()?->customer;
            $poStr = $distinctOrders->isNotEmpty() ? $distinctOrders->pluck('order_number')->join(', ') : ($s->salesOrder?->order_number ?? 'PO');

            $itemsData = [];
            foreach ($s->items as $it) {
                $order = $it->salesOrderItem?->salesOrder;
                $product = $it->salesOrderItem?->product;
                $remQty = $it->remaining_invoicable_quantity;
                $remAmt = $it->remaining_invoicable_amount;

                $itemsData[] = [
                    'id' => $it->id,
                    'sales_order_id' => $order?->id,
                    'sales_order_number' => $order?->order_number ?? 'PO',
                    'sales_order_payment_terms' => $order?->payment_terms,
                    'sales_order_item_id' => $it->sales_order_item_id,
                    'product_id' => $product?->id,
                    'product_name' => $product?->product_name ?? 'Product',
                    'quantity' => (float) $it->quantity,
                    'rate' => (float) $it->unit_value,
                    'total_value' => (float) $it->total_value,
                    'invoiced_quantity' => (float) $it->invoiced_quantity,
                    'invoiced_amount' => (float) $it->invoiced_amount,
                    'remaining_quantity' => (float) $remQty,
                    'remaining_amount' => (float) $remAmt,
                    'is_fully_invoiced' => $remAmt <= 0,
                    'selected' => $remAmt > 0,
                ];
            }

            $shipmentAdvance = (float) $distinctOrders->sum(fn ($o) => (float) $o->unadjustedAdvanceAmount());
            if ($shipmentAdvance == 0 && $s->salesOrder) {
                $shipmentAdvance = (float) $s->salesOrder->unadjustedAdvanceAmount();
            }

            $totalOrderValue = (float) $distinctOrders->sum('total_amount');
            if ($totalOrderValue == 0 && $s->salesOrder) {
                $totalOrderValue = (float) $s->salesOrder->total_amount;
            }

            $shipmentOptions[] = [
                'id' => $s->id,
                'lr_number' => $s->lr_number,
                'transporter' => $s->transporter,
                'shipment_date' => $s->shipment_date?->format('d M Y') ?? '',
                'customer_id' => $firstCust?->id,
                'customer_name' => $firstCust?->company_name ?? 'Client',
                'customer_payment_terms_days' => (int) ($firstCust?->payment_terms_days ?? 30),
                'order_payment_terms' => $distinctOrders->first()?->payment_terms ?? $s->salesOrder?->payment_terms,
                'sales_order_id' => $s->sales_order_id ?? ($distinctOrders->first()?->id ?? null),
                'freight_payment_type' => $s->freight_payment_type,
                'freight_amount' => (float) $s->freight_amount,
                'material_value' => (float) $s->material_value,
                'remaining_material_amount' => (float) $s->remaining_invoicable_material_amount,
                'unadjusted_advance' => $shipmentAdvance,
                'total_order_value' => $totalOrderValue,
                'label' => "LR-{$s->lr_number} (".($firstCust?->company_name ?? 'Client')." · {$poStr}) — Un-Invoiced: ".formatINR($s->remaining_invoicable_material_amount)." [Freight: {$s->freight_payment_type}]",
                'items' => $itemsData,
            ];
        }

        // Group already-loaded sales orders by customer (no duplicate query)
        $allOrdersGrouped = $allOrders->groupBy('customer_id');

        $customerOrdersData = [];
        foreach ($customers as $c) {
            $cOrders = $allOrdersGrouped->get($c->id, collect());
            $customerOrdersData[$c->id] = $cOrders->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'po_number' => $o->po_number,
                'payment_terms' => $o->payment_terms,
                'total_amount' => (float) $o->total_amount,
                'remaining_amount' => (float) $o->remainingInvoicableAmount(),
                'advance_received' => (float) $o->advance_received,
                'unadjusted_advance' => (float) $o->unadjustedAdvanceAmount(),
            ])->toArray();
        }

        $customersMap = $customers->keyBy('id')->map(fn ($c) => [
            'id' => $c->id,
            'company_name' => $c->company_name,
            'payment_terms_days' => (int) ($c->payment_terms_days ?? 30),
        ])->toArray();

        return view('invoices.index', compact(
            'invoices',
            'receipts',
            'totalBilled',
            'totalReceived',
            'totalOutstanding',
            'pendingCount',
            'allInvoicesCount',
            'unpaidCount',
            'overdueCount',
            'paidCount',
            'receiptsCount',
            'bankCreditsCount',
            'advanceOffsetsCount',
            'customers',
            'products',
            'orders',
            'shipments',
            'shipmentOptions',
            'customerOrdersData',
            'customersMap'
        ));
    }

    public function store(Request $request)
    {
        $tenantId = $this->authorizePermissionAction('manage-invoices', 'Unauthorized: You do not have permission to generate tax invoices.');

        $validated = $request->validate([
            'customer_id' => ['required', $this->tenantExists('customers', 'id', $tenantId)],
            'sales_order_id' => ['nullable', $this->tenantExists('sales_orders', 'id', $tenantId)],
            'commercial_shipment_id' => ['nullable', $this->tenantExists('commercial_shipments', 'id', $tenantId)],
            'invoice_number' => ['required', 'string', 'max:100', $this->tenantUnique('invoices', 'invoice_number', null, $tenantId)],
            'invoice_date' => 'required|date',
            'due_date' => 'nullable|date',
            'material_subtotal' => 'nullable|numeric|min:0',
            'freight_amount' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string',
            'invoice_document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:25600',
            'advance_deduction_amount' => 'nullable|numeric|min:0',
            'selected_items' => 'nullable|array',
            'selected_items.*.commercial_shipment_item_id' => ['required_with:selected_items', $this->tenantExists('commercial_shipment_items', 'id', $tenantId)],
            'selected_items.*.quantity' => 'required_with:selected_items|numeric|min:0.01',
            'selected_items.*.rate' => 'required_with:selected_items|numeric|min:0',
            'selected_items.*.amount' => 'required_with:selected_items|numeric|min:0.01',
            'items' => 'nullable|array',
            'items.*.product_id' => ['nullable', $this->tenantExists('products', 'id', $tenantId)],
            'items.*.order_id' => ['nullable', $this->tenantExists('sales_orders', 'id', $tenantId)],
        ]);

        DB::beginTransaction();
        try {
            $shipment = null;
            $order = null;
            $materialSubtotal = 0;
            $linkedPoList = [];
            $firstOrderId = null;

            // SCENARIO 1: Specific line items from Shipment LR are selected
            if (! empty($validated['selected_items']) && count($validated['selected_items']) > 0) {
                if (! empty($validated['commercial_shipment_id'])) {
                    $shipment = CommercialShipment::where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->findOrFail($validated['commercial_shipment_id']);
                }

                $sItemIds = collect($validated['selected_items'])
                    ->pluck('commercial_shipment_item_id')
                    ->map(fn ($v) => (int) $v)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $lockedSItems = CommercialShipmentItem::with('salesOrderItem.salesOrder', 'salesOrderItem.product')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $sItemIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $remainingByItem = [];
                foreach ($validated['selected_items'] as $idx => $itemInput) {
                    $sItem = $lockedSItems->get((int) $itemInput['commercial_shipment_item_id'])
                        ?? throw ValidationException::withMessages(["selected_items.{$idx}.commercial_shipment_item_id" => ['Shipment item not found.']]);

                    if ($shipment && (int) $sItem->commercial_shipment_id !== (int) $shipment->id) {
                        throw ValidationException::withMessages([
                            "selected_items.{$idx}.commercial_shipment_item_id" => ['The selected shipment item does not belong to the selected commercial shipment.'],
                        ]);
                    }
                    if (! $sItem->salesOrderItem?->product_id) {
                        throw ValidationException::withMessages([
                            "selected_items.{$idx}.commercial_shipment_item_id" => ['Shipment line item is missing a valid product reference.'],
                        ]);
                    }

                    $itemQty = (float) $itemInput['quantity'];
                    $itemRate = (float) $itemInput['rate'];
                    $itemAmt = (float) $itemInput['amount'];

                    // Cumulative balance check per line item under lock
                    $remainingByItem[$sItem->id] = ($remainingByItem[$sItem->id] ?? $sItem->remaining_invoicable_amount) - $itemAmt;
                    if ($remainingByItem[$sItem->id] < -0.01) {
                        $remAmt = $sItem->remaining_invoicable_amount;
                        DB::rollBack();

                        return back()->with('error', '🚫 Disallowed: Invoiced amount ('.formatINR($itemAmt).') exceeds remaining un-invoiced amount ('.formatINR($remAmt).") for {$sItem->salesOrderItem?->product?->product_name} on PO {$sItem->salesOrderItem?->salesOrder?->order_number}.");
                    }

                    $materialSubtotal += $itemAmt;

                    $poNum = $sItem->salesOrderItem?->salesOrder?->order_number;
                    if ($poNum && ! in_array($poNum, $linkedPoList)) {
                        $linkedPoList[] = $poNum;
                    }
                    if (! $firstOrderId && $sItem->salesOrderItem?->sales_order_id) {
                        $firstOrderId = $sItem->salesOrderItem->sales_order_id;
                    }
                }
            } else {
                // SCENARIO 2: Fallback manual subtotal / single PO invoice
                $materialSubtotal = (float) ($validated['material_subtotal'] ?? 0);

                if ($materialSubtotal <= 0) {
                    DB::rollBack();

                    return back()->with('error', '🚫 Please enter a valid material subtotal or select shipment items.');
                }

                if (! empty($validated['commercial_shipment_id'])) {
                    $shipment = CommercialShipment::where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->findOrFail($validated['commercial_shipment_id']);
                    if ($materialSubtotal > $shipment->remaining_invoicable_material_amount) {
                        DB::rollBack();

                        return back()->with('error', '🚫 Disallowed: Material subtotal ('.formatINR($materialSubtotal).') exceeds the remaining un-invoiced material value ('.formatINR($shipment->remaining_invoicable_material_amount).") on Shipment LR {$shipment->lr_number}.");
                    }
                    $linkedPoList = $shipment->getDistinctOrders()->pluck('order_number')->toArray();
                }

                if (! empty($validated['sales_order_id'])) {
                    $order = SalesOrder::where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->findOrFail($validated['sales_order_id']);
                    if ((int) $order->customer_id !== (int) $validated['customer_id']) {
                        throw ValidationException::withMessages([
                            'sales_order_id' => ['The selected sales order does not belong to the chosen customer.'],
                        ]);
                    }
                    if (! $shipment && $order) {
                        // Auto-resolve shipment from sales order if dispatched
                        $shipment = CommercialShipment::where('tenant_id', $tenantId)
                            ->whereHas('items.salesOrderItem', function ($q) use ($order) {
                                $q->where('sales_order_id', $order->id);
                            })
                            ->latest('shipment_date')
                            ->lockForUpdate()
                            ->first();
                    }
                    if ($materialSubtotal > $order->remainingInvoicableAmount()) {
                        DB::rollBack();

                        return back()->with('error', '🚫 Disallowed: Material subtotal ('.formatINR($materialSubtotal).") exceeds un-invoiced balance on PO {$order->order_number}.");
                    }
                    if (! in_array($order->order_number, $linkedPoList)) {
                        $linkedPoList[] = $order->order_number;
                    }
                    $firstOrderId = $order->id;
                }
            }

            $materialSubtotal = round((float) $materialSubtotal, 2);
            $freightAmount = round((float) ($validated['freight_amount'] ?? 0), 2);
            $otherCharges = round((float) ($validated['other_charges'] ?? 0), 2);
            $subtotal = round($materialSubtotal + $freightAmount + $otherCharges, 2);
            $gstRate = isset($validated['gst_rate']) && $validated['gst_rate'] !== null && $validated['gst_rate'] !== ''
                ? round((float) $validated['gst_rate'], 2)
                : 5.00;
            $gstAmount = round($subtotal * ($gstRate / 100), 2);
            $totalAmount = round($subtotal + $gstAmount, 2);

            $cust = Customer::where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($validated['customer_id']);
            $invDate = Carbon::parse($validated['invoice_date']);
            $dueDate = ! empty($validated['due_date']) ? Carbon::parse($validated['due_date']) : null;

            $linkedPosString = ! empty($linkedPoList) ? implode(', ', $linkedPoList) : null;

            // Lock all linked sales orders before computing / deducting unadjusted advances
            $orderIdsToLock = collect();
            if ($order) {
                $orderIdsToLock->push($order->id);
            }
            if ($request->has('items') && is_array($request->input('items'))) {
                $orderIdsToLock = $orderIdsToLock->merge(collect($request->input('items'))->pluck('order_id')->filter());
            }
            if ($shipment) {
                $orderIdsToLock = $orderIdsToLock->merge($shipment->getDistinctOrders()->pluck('id'));
            }
            $uniqueOrderIds = $orderIdsToLock->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();

            $linkedOrders = ! empty($uniqueOrderIds)
                ? SalesOrder::where('tenant_id', $tenantId)
                    ->whereIn('id', $uniqueOrderIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : collect();

            foreach ($linkedOrders as $so) {
                if (! $firstOrderId) {
                    $firstOrderId = $so->id;
                }
                if (! in_array($so->order_number, $linkedPoList)) {
                    $linkedPoList[] = $so->order_number;
                }
            }
            $linkedPosString = ! empty($linkedPoList) ? implode(', ', $linkedPoList) : null;

            $totalAvailableAdvance = $linkedOrders->sum(fn ($so) => $so->unadjustedAdvanceAmount());

            if ($request->has('advance_deduction_amount') && $request->input('advance_deduction_amount') !== null && $request->input('advance_deduction_amount') !== '') {
                $desiredAdvance = (float) $request->input('advance_deduction_amount');
                $advanceApplied = max(0, min($desiredAdvance, $totalAmount, (float) $totalAvailableAdvance));
            } else {
                $advanceApplied = min($totalAmount, (float) $totalAvailableAdvance);
            }

            $advanceApplied = round((float) $advanceApplied, 2);
            $balanceDue = max(0.0, round($totalAmount - $advanceApplied, 2));
            $invStatus = $balanceDue <= 0 ? 'PAID' : ($advanceApplied > 0 ? 'PART_PAID' : 'ISSUED');

            if (! $dueDate) {
                if ($balanceDue <= 0 && $advanceApplied > 0) {
                    $dueDate = $invDate->copy();
                } else {
                    $creditDays = (int) ($cust->payment_terms_days ?: 30);
                    $firstOrderTerms = $order?->payment_terms ?? $linkedOrders->first()?->payment_terms;
                    if ($firstOrderTerms) {
                        if (preg_match('/(\d+)\s*(?:days?|day)/i', $firstOrderTerms, $m)) {
                            $creditDays = (int) $m[1];
                        } elseif (preg_match('/net\s*(\d+)/i', $firstOrderTerms, $m)) {
                            $creditDays = (int) $m[1];
                        } elseif (stripos($firstOrderTerms, 'advance') !== false || stripos($firstOrderTerms, 'immediate') !== false) {
                            $creditDays = 0;
                        }
                    }
                    $dueDate = $invDate->copy()->addDays($creditDays);
                }
            }

            $invoice = Invoice::create([
                'invoice_number' => $validated['invoice_number'],
                'customer_id' => $cust->id,
                'sales_order_id' => $firstOrderId,
                'commercial_shipment_id' => $shipment?->id,
                'linked_po_numbers' => $linkedPosString,
                'invoice_date' => $invDate,
                'due_date' => $dueDate,
                'material_subtotal' => $materialSubtotal,
                'freight_amount' => $freightAmount,
                'other_charges' => $otherCharges,
                'subtotal' => $subtotal,
                'gst_rate' => $gstRate,
                'gst_amount' => $gstAmount,
                'total_amount' => $totalAmount,
                'amount_received' => $advanceApplied,
                'balance_due' => $balanceDue,
                'status' => $invStatus,
                'notes' => $validated['notes'] ?? null,
            ]);

            // If advance was applied, record payment receipt linking advance to invoice
            if ($advanceApplied > 0) {
                $remToApply = $advanceApplied;
                foreach ($linkedOrders as $so) {
                    $unadj = $so->unadjustedAdvanceAmount();
                    if ($unadj > 0 && $remToApply > 0) {
                        $portion = min($unadj, $remToApply);
                        $adjNumber = TenantSequenceService::nextNumber(
                            $tenantId,
                            'payment_receipts',
                            'receipt_number',
                            'ADJ-'.$invDate->format('Ymd'),
                            3
                        );

                        PaymentReceipt::create([
                            'tenant_id' => $invoice->tenant_id,
                            'receipt_number' => $adjNumber,
                            'invoice_id' => $invoice->id,
                            'sales_order_id' => $so->id,
                            'receipt_type' => 'PO_ADVANCE',
                            'customer_id' => $cust->id,
                            'receipt_date' => $invDate,
                            'amount_received' => $portion,
                            'payment_mode' => 'ADVANCE_OFFSET',
                            'reference_number' => "PO-ADV-{$so->order_number}",
                            'remarks' => "Advance received on PO {$so->order_number} adjusted against Invoice {$invoice->invoice_number}",
                        ]);
                        $remToApply -= $portion;
                    }
                }
            }

            // Save individual invoice line items if selected from shipment
            if (! empty($validated['selected_items'])) {
                foreach ($validated['selected_items'] as $itemInput) {
                    $sItem = CommercialShipmentItem::with('salesOrderItem')->findOrFail($itemInput['commercial_shipment_item_id']);
                    if (! $sItem->salesOrderItem?->product_id) {
                        throw new \RuntimeException("Shipment item #{$sItem->id} is missing a product reference.");
                    }
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'commercial_shipment_item_id' => $sItem->id,
                        'sales_order_item_id' => $sItem->sales_order_item_id,
                        'sales_order_id' => $sItem->salesOrderItem?->sales_order_id,
                        'product_id' => $sItem->salesOrderItem->product_id,
                        'quantity' => (float) $itemInput['quantity'],
                        'rate' => (float) $itemInput['rate'],
                        'amount' => (float) $itemInput['amount'],
                    ]);
                }
            } elseif ($request->has('items') && is_array($request->input('items'))) {
                foreach ($request->input('items') as $dItem) {
                    if (! empty($dItem['product_id']) && ! empty($dItem['quantity'])) {
                        $qty = (float) $dItem['quantity'];
                        $rate = (float) ($dItem['rate'] ?? 0);
                        InvoiceItem::create([
                            'invoice_id' => $invoice->id,
                            'product_id' => $dItem['product_id'],
                            'sales_order_id' => ! empty($dItem['order_id']) ? $dItem['order_id'] : null,
                            'quantity' => $qty,
                            'rate' => $rate,
                            'amount' => $qty * $rate,
                        ]);
                    }
                }
            }

            // Update customer totals
            $cust->increment('total_revenue', $totalAmount);
            $invoice->syncAdjustedBalances();
            $cust->recalculateOutstandingAmount();

            // Follow-up task for payment tracking (only if balance remains)
            if ($invoice->adjusted_balance_due > 0) {
                FollowupTask::create([
                    'customer_id' => $cust->id,
                    'type' => 'PAYMENT_FOLLOWUP',
                    'reason' => "Payment follow-up for Tax Invoice {$invoice->invoice_number} (Balance: ".formatINR($balanceDue).')',
                    'priority' => 'HIGH',
                    'due_date' => $dueDate->copy()->subDays(5),
                    'status' => 'PENDING',
                    'pending_item' => "Payment settlement for {$invoice->invoice_number}",
                    'next_action' => 'Send WhatsApp invoice reminder and check expected RTGS payment date',
                ]);
            }

            $linkInfo = [];
            if ($linkedPosString) {
                $linkInfo[] = "PO(s): {$linkedPosString}";
            }
            if ($shipment) {
                $linkInfo[] = "LR: {$shipment->lr_number}";
            }
            $linkStr = ! empty($linkInfo) ? ' against '.implode(' & ', $linkInfo) : '';

            $advNote = $advanceApplied > 0 ? ' (Less '.formatINR($advanceApplied).' advance adjusted, Balance Due: '.formatINR($balanceDue).')' : '';
            ActivityLog::create([
                'customer_id' => $cust->id,
                'activity_type' => 'NOTE',
                'title' => "Invoice Generated ({$invoice->invoice_number})",
                'description' => 'Generated Tax Invoice for '.formatINR($totalAmount)."{$advNote} (Due: ".$dueDate->format('d M Y')."){$linkStr}.".($freightAmount > 0 ? ' (Incl. '.formatINR($freightAmount).' freight)' : ''),
            ]);

            // 1. Attach supporting document if uploaded inside transaction form
            if ($request->hasFile('invoice_document')) {
                $this->documentService->attachInvoiceSupportingDoc($invoice, $request->file('invoice_document'), $validated['notes'] ?? null);
            }

            // 2. Automatically generate and store ERP Tax Invoice PDF
            $this->documentService->generateAndStoreInvoicePdf($invoice);

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            $successMsg = "✓ Tax Invoice {$invoice->invoice_number} created for ".formatINR($totalAmount);
            if ($advanceApplied > 0) {
                $successMsg .= ' ('.formatINR($advanceApplied).' advance adjusted, Balance due: '.formatINR($balanceDue).')';
            }
            $successMsg .= ' linked to '.($linkedPosString ?: 'PO').'!';

            return redirect()->route('invoices.index')->with('success', $successMsg);
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice generation failed: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Invoice generation failed'));
        }
    }

    public function update(Request $request, $id)
    {
        $tenantId = $this->authorizePermissionAction('manage-invoices', 'Unauthorized: You do not have permission to update invoices.');
        $invoice = Invoice::with(['receipts', 'customer'])->findOrFail($id);
        $this->assertSameTenant($invoice, $tenantId);

        // RULE: Cannot edit if any payment has been received
        if ($invoice->amount_received > 0 || $invoice->receipts()->count() > 0 || in_array($invoice->status, ['PAID', 'PART_PAID'])) {
            return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} has already received payment settlements (".formatINR($invoice->amount_received).'). It cannot be edited.');
        }

        $validated = $request->validate([
            'invoice_number' => ['required', 'string', 'max:100', $this->tenantUnique('invoices', 'invoice_number', $invoice->id, $tenantId)],
            'invoice_date' => 'required|date',
            'due_date' => 'nullable|date',
            'material_subtotal' => 'required|numeric|min:0.01',
            'freight_amount' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $invoice = Invoice::with(['receipts', 'customer', 'salesOrder', 'commercialShipment', 'items.product'])
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($invoice->amount_received > 0 || $invoice->receipts()->exists() || in_array($invoice->status, ['PAID', 'PART_PAID'])) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} cannot be edited after payment receipts have been recorded.");
            }

            $materialSubtotal = round((float) $validated['material_subtotal'], 2);
            $freightAmount = round((float) ($validated['freight_amount'] ?? 0), 2);
            $otherCharges = round((float) ($validated['other_charges'] ?? 0), 2);
            $subtotal = round($materialSubtotal + $freightAmount + $otherCharges, 2);

            $gstRate = isset($validated['gst_rate']) && $validated['gst_rate'] !== null && $validated['gst_rate'] !== ''
                ? round((float) $validated['gst_rate'], 2)
                : (float) ($invoice->gst_rate ?? 5.00);
            $gstAmount = round($subtotal * ($gstRate / 100), 2);
            $newTotalAmount = round($subtotal + $gstAmount, 2);

            if ($invoice->sales_order_id) {
                $lockedOrder = SalesOrder::where('tenant_id', $tenantId)
                    ->where('id', $invoice->sales_order_id)
                    ->lockForUpdate()
                    ->first();
                if ($lockedOrder) {
                    $oldMat = (float) ($invoice->material_subtotal > 0 ? $invoice->material_subtotal : $invoice->subtotal);
                    $deltaMat = round($materialSubtotal - $oldMat, 2);
                    if ($deltaMat > 0 && $deltaMat > $lockedOrder->remainingInvoicableAmount()) {
                        DB::rollBack();

                        return back()->with('error', '🚫 Disallowed: Updated material subtotal ('.formatINR($materialSubtotal).") exceeds remaining un-invoiced balance on PO {$lockedOrder->order_number}.");
                    }
                }
            }

            $oldTotalAmount = (float) $invoice->total_amount;
            $difference = round($newTotalAmount - $oldTotalAmount, 2);

            $cust = Customer::where('tenant_id', $tenantId)
                ->where('id', $invoice->customer_id)
                ->lockForUpdate()
                ->firstOrFail();

            $invoice->update([
                'invoice_number' => $validated['invoice_number'],
                'invoice_date' => Carbon::parse($validated['invoice_date']),
                'due_date' => ! empty($validated['due_date']) ? Carbon::parse($validated['due_date']) : $invoice->due_date,
                'material_subtotal' => $materialSubtotal,
                'freight_amount' => $freightAmount,
                'other_charges' => $otherCharges,
                'subtotal' => $subtotal,
                'gst_rate' => $gstRate,
                'gst_amount' => $gstAmount,
                'total_amount' => $newTotalAmount,
                'balance_due' => $newTotalAmount,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Adjust customer revenue and reconcile invoice/customer balances
            if ($difference > 0) {
                $cust->increment('total_revenue', $difference);
            } elseif ($difference < 0) {
                $cust->decrement('total_revenue', min(abs($difference), (float) $cust->total_revenue));
            }

            $invoice->syncAdjustedBalances();
            $cust->recalculateOutstandingAmount();

            $this->documentService->generateAndStoreInvoicePdf($invoice->fresh(['customer', 'salesOrder', 'commercialShipment', 'items.product', 'tenant']));

            ActivityLog::create([
                'customer_id' => $cust->id,
                'activity_type' => 'NOTE',
                'title' => "Invoice Updated ({$invoice->invoice_number})",
                'description' => 'Updated invoice value to '.formatINR($newTotalAmount).'.',
            ]);

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            return redirect()->route('invoices.index')->with('success', "✓ Tax Invoice {$invoice->invoice_number} updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Invoice update failed for #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Invoice update failed'));
        }
    }

    public function destroy($id)
    {
        $tenantId = $this->authorizeAdminAction('Unauthorized: Only organization administrators can delete invoices.');
        $invoice = Invoice::findOrFail($id);
        $this->assertSameTenant($invoice, $tenantId);

        DB::beginTransaction();
        try {
            $invoice = Invoice::with(['receipts', 'customer'])
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($id);

            // RULE 1: Cannot delete if any payment has been received
            if ($invoice->amount_received > 0 || $invoice->receipts()->exists() || in_array($invoice->status, ['PAID', 'PART_PAID'])) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} has already received payment settlements (".formatINR($invoice->amount_received).'). It cannot be deleted.');
            }

            // RULE 2: Cannot delete if Credit or Debit Notes reference this invoice
            if ($invoice->creditDebitNotes()->exists()) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} has linked Credit/Debit Note(s). Cancel or retain notes instead of deleting the invoice.");
            }

            $invNo = $invoice->invoice_number;
            $amt = (float) $invoice->total_amount;
            $cust = Customer::where('tenant_id', $tenantId)
                ->where('id', $invoice->customer_id)
                ->lockForUpdate()
                ->first();

            $invoice->delete();

            // Reconcile customer revenue and outstanding AR balance
            if ($cust) {
                $cust->decrement('total_revenue', min($amt, $cust->total_revenue));
                $cust->recalculateOutstandingAmount();
            }

            if ($cust) {
                ActivityLog::create([
                    'customer_id' => $cust->id,
                    'activity_type' => 'NOTE',
                    'title' => "Invoice Deleted ({$invNo})",
                    'description' => "Cancelled and deleted Tax Invoice {$invNo} for ".formatINR($amt).'.',
                ]);
            }

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            return redirect()->route('invoices.index')->with('success', "✓ Invoice {$invNo} has been deleted and customer ledger adjusted.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Invoice deletion failed for #{$id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Invoice deletion failed'));
        }
    }

    public function storeReceipt(Request $request)
    {
        $tenantId = $this->authorizePermissionAction('manage-invoices', 'Unauthorized: You do not have permission to record payment receipts.');

        $validated = $request->validate([
            'invoice_id' => ['required', $this->tenantExists('invoices', 'id', $tenantId)],
            'receipt_date' => 'required|date',
            'amount_received' => 'required|numeric|min:0.01',
            'payment_mode' => 'required|string',
            'reference_number' => 'nullable|string|max:100',
            'remarks' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $inv = Invoice::where('id', $validated['invoice_id'])->lockForUpdate()->firstOrFail();
            $amt = round((float) $validated['amount_received'], 2);
            $cust = Customer::where('id', $inv->customer_id)->lockForUpdate()->firstOrFail();

            // RULE: Amount received cannot exceed invoice adjusted balance due
            $adjBalance = $inv->adjusted_balance_due;
            if ($amt > round($adjBalance, 2)) {
                DB::rollBack();

                return back()->with('error', '🚫 Disallowed: Receipt amount ('.formatINR($amt).') exceeds the invoice balance due ('.formatINR($adjBalance).") on {$inv->invoice_number}.");
            }

            $receiptNumber = TenantSequenceService::nextNumber(
                (int) $inv->tenant_id,
                'payment_receipts',
                'receipt_number',
                'RCP-'.date('Ymd'),
                3
            );

            $receipt = PaymentReceipt::create([
                'tenant_id' => $inv->tenant_id,
                'receipt_number' => $receiptNumber,
                'invoice_id' => $inv->id,
                'customer_id' => $cust->id,
                'receipt_date' => Carbon::parse($validated['receipt_date']),
                'amount_received' => $amt,
                'payment_mode' => $validated['payment_mode'],
                'reference_number' => $validated['reference_number'] ?? null,
                'remarks' => $validated['remarks'] ?? 'Payment settled against invoice',
            ]);

            // Recalculate invoice payments and synchronize balances
            $newReceived = round((float) $inv->amount_received + $amt, 2);
            $inv->amount_received = $newReceived;
            $inv->syncAdjustedBalances();

            // Reconcile customer outstanding balance
            $cust->recalculateOutstandingAmount();

            // If invoice is fully settled, mark payment follow-up tasks as COMPLETED
            if ($inv->is_settled) {
                FollowupTask::where('customer_id', $cust->id)
                    ->where('status', 'PENDING')
                    ->where(function ($q) use ($inv) {
                        $q->where('type', 'PAYMENT_FOLLOWUP')
                            ->where(function ($sq) use ($inv) {
                                $sq->where('pending_item', 'like', "%{$inv->invoice_number}%")
                                    ->orWhere('reason', 'like', "%{$inv->invoice_number}%")
                                    ->orWhere('related_entity_id', $inv->id);
                            });
                    })
                    ->update([
                        'status' => 'COMPLETED',
                        'completed_at' => Carbon::now(),
                        'outcome_notes' => "Invoice {$inv->invoice_number} 100% paid and settled via {$receipt->payment_mode}.",
                    ]);
            }

            ActivityLog::create([
                'tenant_id' => $inv->tenant_id,
                'customer_id' => $cust->id,
                'activity_type' => 'PAYMENT',
                'title' => 'Payment Received ('.formatINR($amt).')',
                'description' => "Received via {$receipt->payment_mode} (Ref: {$receipt->reference_number}) against {$inv->invoice_number}.",
            ]);

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            return redirect()->route('invoices.index')->with('success', '✓ Payment of '.formatINR($amt)." recorded against {$inv->invoice_number}!");
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404, 'Invoice or Customer record not found.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Payment receipt creation failed: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->with('error', $this->safeExceptionMessage($e, 'Payment receipt recording failed'));
        }
    }

    /**
     * Download or stream the official ERP-generated Tax Invoice PDF.
     */
    public function downloadPdf($id)
    {
        $tenantId = $this->requireTenantContext();
        $invoice = Invoice::with(['customer', 'salesOrder', 'commercialShipment', 'items.product', 'invoiceDocument.activeVersion'])->findOrFail($id);
        $this->assertSameTenant($invoice, $tenantId);

        $activeFilePath = $invoice->invoiceDocument?->activeVersion?->file_path;
        if ($activeFilePath) {
            $disk = resolveStorageDiskForFile($activeFilePath);
            if (Storage::disk($disk)->exists($activeFilePath)) {
                $stream = Storage::disk($disk)->readStream($activeFilePath);

                return response()->stream(function () use ($stream) {
                    fpassthru($stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="Tax_Invoice_'.$invoice->invoice_number.'.pdf"',
                ]);
            }
        }

        // Generate and store if not exists yet
        $doc = $this->documentService->generateAndStoreInvoicePdf($invoice);
        if ($doc && $doc->activeVersion) {
            $path = $doc->activeVersion->file_path;
            $disk = resolveStorageDiskForFile($path);
            if (Storage::disk($disk)->exists($path)) {
                $stream = Storage::disk($disk)->readStream($path);

                return response()->stream(function () use ($stream) {
                    fpassthru($stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="Tax_Invoice_'.$invoice->invoice_number.'.pdf"',
                ]);
            }
        }

        // Direct fallback stream
        $pdf = Pdf::loadView('invoices.pdf', compact('invoice'))->setPaper('a4', 'portrait');

        return $pdf->stream('Tax_Invoice_'.$invoice->invoice_number.'.pdf');
    }
}
