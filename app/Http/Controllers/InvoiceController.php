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
use App\Models\User;
use App\Services\DocumentTransactionService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    use AuthorizesRequests;

    protected DocumentTransactionService $documentService;

    public function __construct(DocumentTransactionService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $search = trim((string) $request->query('q', ''));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));

        // Aggregate KPIs across all tenant invoices (minimal columns, lightweight customer select)
        $allInvoicesForMetrics = Invoice::with([
            'customer:id,public_id,company_name',
            'creditDebitNotes:id,invoice_id,note_type,status,total_amount',
        ])
            ->select(['id', 'public_id', 'invoice_number', 'customer_id', 'total_amount', 'amount_received', 'balance_due', 'status', 'due_date', 'invoice_date'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->get();

        $allInvoicesCount = $allInvoicesForMetrics->count();
        $totalBilled = (float) $allInvoicesForMetrics->sum('total_amount');
        $totalReceived = (float) $allInvoicesForMetrics->sum('amount_received');
        $totalOutstanding = (float) $allInvoicesForMetrics->sum(fn ($i) => $i->adjusted_balance_due);
        $pendingCount = $allInvoicesForMetrics->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0)->count();
        $overdueCount = $allInvoicesForMetrics->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0 && $i->due_date && $i->due_date->isPast())->count();
        $paidCount = $allInvoicesForMetrics->filter(fn ($i) => $i->status === 'PAID' || $i->is_settled)->count();
        $unpaidInvoices = $allInvoicesForMetrics->filter(fn ($i) => $i->adjusted_balance_due > 0)->values();

        // Paginated invoice query with search & status filters
        $query = Invoice::with([
            'customer',
            'salesperson',
            'salesOrder.shipments.lrDocument',
            'commercialShipment.lrDocument',
            'receipts',
            'creditDebitNotes',
            'items.product',
            'items.salesOrder',
            'invoiceDocument.activeVersion',
            'documents.activeVersion',
        ])->orderByDesc('invoice_date')->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('linked_po_numbers', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('company_name', 'like', "%{$search}%")
                            ->orWhere('city', 'like', "%{$search}%")
                            ->orWhere('customer_code', 'like', "%{$search}%");
                    })
                    ->orWhereHas('salesOrder', fn ($oq) => $oq->where('order_number', 'like', "%{$search}%"))
                    ->orWhereHas('commercialShipment', fn ($sq) => $sq->where('lr_number', 'like', "%{$search}%"));
            });
        }

        if ($status === 'PAID') {
            $query->where('status', 'PAID');
        } elseif ($status === 'UNPAID') {
            $query->where('status', '!=', 'PAID')->where('balance_due', '>', 0);
        } elseif ($status === 'OVERDUE') {
            $query->where('status', '!=', 'PAID')
                ->where('balance_due', '>', 0)
                ->where('due_date', '<', Carbon::now());
        }

        $invoices = $query->paginate(15)->withQueryString();

        // Batch-resolve effective shipments without N+1 queries
        $orderIdsNeedingShipment = $invoices->getCollection()
            ->filter(fn ($inv) => ! $inv->commercial_shipment_id && $inv->sales_order_id)
            ->pluck('sales_order_id')
            ->unique()
            ->values();

        $shipmentsByOrderId = [];
        if ($orderIdsNeedingShipment->isNotEmpty()) {
            $batchShipments = CommercialShipment::with(['items.salesOrderItem', 'lrDocument'])
                ->whereHas('items.salesOrderItem', fn ($q) => $q->whereIn('sales_order_id', $orderIdsNeedingShipment))
                ->orderByDesc('shipment_date')
                ->get();

            foreach ($batchShipments as $shp) {
                foreach ($shp->items as $sItem) {
                    $oid = $sItem->salesOrderItem?->sales_order_id;
                    if ($oid && ! isset($shipmentsByOrderId[$oid])) {
                        $shipmentsByOrderId[$oid] = $shp;
                    }
                }
            }
        }

        $resolvedShipments = [];
        foreach ($invoices as $inv) {
            if ($inv->commercialShipment) {
                $resolvedShipments[$inv->public_id] = $inv->commercialShipment;
            } elseif ($inv->salesOrder && $inv->salesOrder->shipments->isNotEmpty()) {
                $resolvedShipments[$inv->public_id] = $inv->salesOrder->shipments->sortByDesc('shipment_date')->first();
            } elseif ($inv->sales_order_id && isset($shipmentsByOrderId[$inv->sales_order_id])) {
                $resolvedShipments[$inv->public_id] = $shipmentsByOrderId[$inv->sales_order_id];
            } else {
                $resolvedShipments[$inv->public_id] = null;
            }
        }

        // Paginated payment receipts & receipt metrics (single aggregate query)
        $receiptStats = PaymentReceipt::query()
            ->selectRaw("
                COUNT(*) as total_count,
                SUM(CASE WHEN payment_mode != 'ADVANCE_OFFSET' THEN 1 ELSE 0 END) as bank_count,
                SUM(CASE WHEN payment_mode = 'ADVANCE_OFFSET' THEN 1 ELSE 0 END) as offset_count
            ")
            ->first();
        $totalReceiptsCount = (int) ($receiptStats->total_count ?? 0);
        $bankCreditsCount = (int) ($receiptStats->bank_count ?? 0);
        $advanceOffsetsCount = (int) ($receiptStats->offset_count ?? 0);

        $receipts = PaymentReceipt::with(['customer', 'invoice'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'receipts_page')
            ->withQueryString();

        $customers = Customer::orderBy('company_name')->get();
        $products = Product::orderBy('product_name')->get();
        $salespeople = auth()->user()?->isAdmin()
            ? User::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'public_id', 'name'])
            : collect();

        $orders = SalesOrder::with(['customer', 'invoices', 'paymentReceipts'])
            ->orderByDesc('order_date')
            ->get()
            ->filter(fn ($o) => $o->remainingInvoicableAmount() > 0);

        $shipments = CommercialShipment::with([
            'salesOrder.customer',
            'salesOrder.paymentReceipts',
            'items.salesOrderItem.product',
            'items.salesOrderItem.salesOrder.paymentReceipts',
            'items.invoiceItems',
            'invoices',
        ])
            ->orderByDesc('shipment_date')
            ->get()
            ->filter(fn ($s) => $s->remaining_invoicable_material_amount > 0);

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
                    'sales_order_public_id' => $order?->public_id,
                    'sales_order_number' => $order?->order_number ?? 'PO',
                    'sales_order_payment_terms' => $order?->payment_terms,
                    'sales_order_item_id' => $it->sales_order_item_id,
                    'product_public_id' => $product?->public_id,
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
                'public_id' => $s->public_id,
                'lr_number' => $s->lr_number,
                'transporter' => $s->transporter,
                'shipment_date' => $s->shipment_date?->format('d M Y') ?? '',
                'customer_public_id' => $firstCust?->public_id,
                'customer_name' => $firstCust?->company_name ?? 'Client',
                'customer_payment_terms_days' => (int) ($firstCust?->payment_terms_days ?? 30),
                'order_payment_terms' => $distinctOrders->first()?->payment_terms ?? $s->salesOrder?->payment_terms,
                'sales_order_public_id' => $s->salesOrder?->public_id ?? ($distinctOrders->first()?->public_id ?? null),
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

        $allOrdersGrouped = SalesOrder::with(['invoices', 'paymentReceipts'])
            ->orderByDesc('order_date')
            ->get()
            ->groupBy('customer_id');

        $customerOrdersData = [];
        foreach ($customers as $c) {
            $cOrders = $allOrdersGrouped->get($c->id, collect());
            $customerOrdersData[$c->public_id] = $cOrders->map(fn ($o) => [
                'public_id' => $o->public_id,
                'order_number' => $o->order_number,
                'po_number' => $o->po_number,
                'payment_terms' => $o->payment_terms,
                'total_amount' => (float) $o->total_amount,
                'remaining_amount' => (float) $o->remainingInvoicableAmount(),
                'advance_received' => (float) $o->advance_received,
                'unadjusted_advance' => (float) $o->unadjustedAdvanceAmount(),
            ])->toArray();
        }

        $customersMap = $customers->keyBy('public_id')->map(fn ($c) => [
            'public_id' => $c->public_id,
            'company_name' => $c->company_name,
            'payment_terms_days' => (int) ($c->payment_terms_days ?? 30),
        ])->toArray();

        return view('invoices.index', compact(
            'invoices',
            'unpaidInvoices',
            'resolvedShipments',
            'receipts',
            'totalReceiptsCount',
            'bankCreditsCount',
            'advanceOffsetsCount',
            'totalBilled',
            'totalReceived',
            'totalOutstanding',
            'pendingCount',
            'allInvoicesCount',
            'overdueCount',
            'paidCount',
            'customers',
            'products',
            'salespeople',
            'orders',
            'shipments',
            'shipmentOptions',
            'customerOrdersData',
            'customersMap',
            'search',
            'status'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Invoice::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $this->normalizeInvoiceInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'sales_order_id' => ['nullable', Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'commercial_shipment_id' => ['nullable', Rule::exists('commercial_shipments', 'id')->where('tenant_id', $tenantId)],
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'invoice_number' => ['required', 'string', 'max:100', Rule::unique('invoices', 'invoice_number')->where('tenant_id', $tenantId)],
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
            'selected_items.*.commercial_shipment_item_id' => ['required_with:selected_items', Rule::exists('commercial_shipment_items', 'id')->where('tenant_id', $tenantId)],
            'selected_items.*.quantity' => 'required_with:selected_items|numeric|min:0.01',
            'selected_items.*.rate' => 'required_with:selected_items|numeric|min:0',
            'selected_items.*.amount' => 'required_with:selected_items|numeric|min:0.01',
            'items' => 'nullable|array',
            'items.*.product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.order_id' => ['nullable', Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => 'nullable|numeric|min:0.01',
            'items.*.rate' => 'nullable|numeric|min:0',
        ]);

        $salespersonId = auth()->id();
        if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
            $salespersonId = (int) $validated['salesperson_id'];
        }

        DB::beginTransaction();
        try {
            $shipment = null;
            $order = null;
            $materialSubtotal = 0.0;
            $linkedPoList = [];
            $firstOrderId = null;

            if (! empty($validated['selected_items']) && count($validated['selected_items']) > 0) {
                if (! empty($validated['commercial_shipment_id'])) {
                    $shipment = CommercialShipment::where('tenant_id', $tenantId)->findOrFail($validated['commercial_shipment_id']);
                }

                foreach ($validated['selected_items'] as $itemInput) {
                    $sItem = CommercialShipmentItem::with('salesOrderItem.salesOrder', 'salesOrderItem.product')
                        ->where('tenant_id', $tenantId)
                        ->findOrFail($itemInput['commercial_shipment_item_id']);
                    $itemAmt = (float) $itemInput['amount'];

                    $remAmt = $sItem->remaining_invoicable_amount;
                    if ($itemAmt > ($remAmt + 0.01)) {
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
                $materialSubtotal = (float) ($validated['material_subtotal'] ?? 0);

                if ($materialSubtotal <= 0) {
                    DB::rollBack();

                    return back()->with('error', '🚫 Please enter a valid material subtotal or select shipment items.');
                }

                if (! empty($validated['commercial_shipment_id'])) {
                    $shipment = CommercialShipment::where('tenant_id', $tenantId)->findOrFail($validated['commercial_shipment_id']);
                    if ($materialSubtotal > $shipment->remaining_invoicable_material_amount) {
                        DB::rollBack();

                        return back()->with('error', '🚫 Disallowed: Material subtotal ('.formatINR($materialSubtotal).') exceeds the remaining un-invoiced material value ('.formatINR($shipment->remaining_invoicable_material_amount).") on Shipment LR {$shipment->lr_number}.");
                    }
                    $linkedPoList = $shipment->getDistinctOrders()->pluck('order_number')->toArray();
                }

                if (! empty($validated['sales_order_id'])) {
                    $order = SalesOrder::where('tenant_id', $tenantId)->findOrFail($validated['sales_order_id']);
                    if (! $shipment && $order) {
                        $shipment = CommercialShipment::where('tenant_id', $tenantId)
                            ->whereHas('items.salesOrderItem', fn ($q) => $q->where('sales_order_id', $order->id))
                            ->latest('shipment_date')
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

            $freightAmount = (float) ($validated['freight_amount'] ?? 0);
            $otherCharges = (float) ($validated['other_charges'] ?? 0);
            $subtotal = round($materialSubtotal + $freightAmount + $otherCharges, 2);

            $gstRate = array_key_exists('gst_rate', $validated) && $validated['gst_rate'] !== null && $validated['gst_rate'] !== ''
                ? (float) $validated['gst_rate']
                : 5.0;
            $gstAmount = round($subtotal * ($gstRate / 100), 2);
            $totalAmount = round($subtotal + $gstAmount, 2);

            $cust = Customer::where('tenant_id', $tenantId)->findOrFail($validated['customer_id']);
            $invDate = Carbon::parse($validated['invoice_date']);
            $dueDate = ! empty($validated['due_date']) ? Carbon::parse($validated['due_date']) : null;

            $linkedOrders = collect();
            if ($order) {
                $linkedOrders->push($order);
            }
            if (! empty($validated['items']) && is_array($validated['items'])) {
                $orderIds = collect($validated['items'])->pluck('order_id')->filter()->unique();
                foreach ($orderIds as $oid) {
                    $so = SalesOrder::where('tenant_id', $tenantId)->find($oid);
                    if ($so) {
                        if (! $firstOrderId) {
                            $firstOrderId = $so->id;
                        }
                        if (! in_array($so->order_number, $linkedPoList)) {
                            $linkedPoList[] = $so->order_number;
                        }
                        if (! $linkedOrders->contains('id', $so->id)) {
                            $linkedOrders->push($so);
                        }
                    }
                }
            }
            if ($shipment) {
                foreach ($shipment->getDistinctOrders() as $so) {
                    if (! $linkedOrders->contains('id', $so->id)) {
                        $linkedOrders->push($so);
                    }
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

            $balanceDue = max(0, round($totalAmount - $advanceApplied, 2));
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
                'tenant_id' => $tenantId,
                'salesperson_id' => $salespersonId,
                'invoice_number' => $validated['invoice_number'],
                'customer_id' => $cust->id,
                'sales_order_id' => $firstOrderId,
                'commercial_shipment_id' => $shipment?->id,
                'linked_po_numbers' => $linkedPosString,
                'invoice_date' => $invDate,
                'due_date' => $dueDate,
                'material_subtotal' => $materialSubtotal,
                'freight_amount' => $freightAmount,
                'subtotal' => $subtotal,
                'gst_amount' => $gstAmount,
                'total_amount' => $totalAmount,
                'amount_received' => $advanceApplied,
                'balance_due' => $balanceDue,
                'status' => $invStatus,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($advanceApplied > 0) {
                $remToApply = $advanceApplied;
                foreach ($linkedOrders as $so) {
                    $unadj = $so->unadjustedAdvanceAmount();
                    if ($unadj > 0 && $remToApply > 0) {
                        $portion = min($unadj, $remToApply);
                        PaymentReceipt::create([
                            'tenant_id' => $tenantId,
                            'receipt_number' => $this->generateNextReceiptNumber('ADJ', $tenantId),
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

            if (! empty($validated['selected_items'])) {
                foreach ($validated['selected_items'] as $itemInput) {
                    $sItem = CommercialShipmentItem::with('salesOrderItem')
                        ->where('tenant_id', $tenantId)
                        ->findOrFail($itemInput['commercial_shipment_item_id']);
                    if (! $sItem->salesOrderItem?->product_id) {
                        continue;
                    }
                    InvoiceItem::create([
                        'tenant_id' => $tenantId,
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
            } elseif (! empty($validated['items']) && is_array($validated['items'])) {
                foreach ($validated['items'] as $dItem) {
                    if (! empty($dItem['product_id']) && ! empty($dItem['quantity'])) {
                        $qty = (float) $dItem['quantity'];
                        $rate = (float) ($dItem['rate'] ?? 0);
                        InvoiceItem::create([
                            'tenant_id' => $tenantId,
                            'invoice_id' => $invoice->id,
                            'product_id' => (int) $dItem['product_id'],
                            'sales_order_id' => ! empty($dItem['order_id']) ? (int) $dItem['order_id'] : null,
                            'quantity' => $qty,
                            'rate' => $rate,
                            'amount' => round($qty * $rate, 2),
                        ]);
                    }
                }
            }

            $cust->increment('total_revenue', $totalAmount);
            $invoice->syncAdjustedBalances();
            $cust->recalculateOutstandingAmount();

            if ($invoice->adjusted_balance_due > 0) {
                FollowupTask::create([
                    'tenant_id' => $tenantId,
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
                'tenant_id' => $tenantId,
                'customer_id' => $cust->id,
                'activity_type' => 'NOTE',
                'title' => "Invoice Generated ({$invoice->invoice_number})",
                'description' => 'Generated Tax Invoice for '.formatINR($totalAmount)."{$advNote} (Due: ".$dueDate->format('d M Y')."){$linkStr}.".($freightAmount > 0 ? ' (Incl. '.formatINR($freightAmount).' freight)' : ''),
            ]);

            if ($request->hasFile('invoice_document')) {
                $this->documentService->attachInvoiceSupportingDoc($invoice, $request->file('invoice_document'), $validated['notes'] ?? null);
            }

            $this->documentService->generateAndStoreInvoicePdf($invoice);

            DB::commit();

            $successMsg = "✓ Tax Invoice {$invoice->invoice_number} created for ".formatINR($totalAmount);
            if ($advanceApplied > 0) {
                $successMsg .= ' ('.formatINR($advanceApplied).' advance adjusted, Balance due: '.formatINR($balanceDue).')';
            }
            $successMsg .= ' linked to '.($linkedPosString ?: 'PO').'!';

            return redirect()->route('invoices.index')->with('success', $successMsg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice generation failed: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Invoice generation failed: '.$e->getMessage());
        }
    }

    public function update(Request $request, Invoice $invoice)
    {
        $this->authorize('update', $invoice);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $invoice->load(['receipts', 'customer']);

        if ($invoice->amount_received > 0 || $invoice->receipts()->count() > 0 || in_array($invoice->status, ['PAID', 'PART_PAID'], true)) {
            return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} has already received payment settlements (".formatINR($invoice->amount_received).'). It cannot be edited.');
        }

        // Backward-compatible mapping if legacy subtotal_amount is submitted
        if (! $request->filled('material_subtotal') && $request->filled('subtotal_amount')) {
            $request->merge(['material_subtotal' => $request->input('subtotal_amount')]);
        }

        $validated = $request->validate([
            'invoice_number' => ['required', 'string', 'max:100', Rule::unique('invoices', 'invoice_number')->where('tenant_id', $tenantId)->ignore($invoice->id)],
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
            $materialSubtotal = (float) $validated['material_subtotal'];
            $freightAmount = (float) ($validated['freight_amount'] ?? 0);
            $otherCharges = (float) ($validated['other_charges'] ?? 0);
            $subtotal = round($materialSubtotal + $freightAmount + $otherCharges, 2);

            $gstRate = array_key_exists('gst_rate', $validated) && $validated['gst_rate'] !== null && $validated['gst_rate'] !== ''
                ? (float) $validated['gst_rate']
                : 5.0;
            $gstAmount = round($subtotal * ($gstRate / 100), 2);
            $newTotalAmount = round($subtotal + $gstAmount, 2);

            $oldTotalAmount = (float) $invoice->total_amount;
            $difference = $newTotalAmount - $oldTotalAmount;

            $cust = $invoice->customer;

            $invoice->update([
                'invoice_number' => $validated['invoice_number'],
                'invoice_date' => Carbon::parse($validated['invoice_date']),
                'due_date' => ! empty($validated['due_date']) ? Carbon::parse($validated['due_date']) : $invoice->due_date,
                'material_subtotal' => $materialSubtotal,
                'freight_amount' => $freightAmount,
                'subtotal' => $subtotal,
                'gst_amount' => $gstAmount,
                'total_amount' => $newTotalAmount,
                'balance_due' => $newTotalAmount,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($cust) {
                if ($difference > 0) {
                    $cust->increment('total_revenue', $difference);
                } elseif ($difference < 0) {
                    $cust->decrement('total_revenue', min(abs($difference), (float) $cust->total_revenue));
                }
            }

            $invoice->syncAdjustedBalances();
            if ($cust) {
                $cust->recalculateOutstandingAmount();

                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $cust->id,
                    'activity_type' => 'NOTE',
                    'title' => "Invoice Updated ({$invoice->invoice_number})",
                    'description' => 'Updated invoice value to '.formatINR($newTotalAmount).'.',
                ]);
            }

            $this->documentService->generateAndStoreInvoicePdf($invoice->fresh());

            DB::commit();

            return redirect()->route('invoices.index')->with('success', "✓ Tax Invoice {$invoice->invoice_number} updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Invoice update failed for #{$invoice->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Invoice update failed: '.$e->getMessage());
        }
    }

    public function destroy(Invoice $invoice)
    {
        $this->authorize('delete', $invoice);

        $invoice->load(['receipts', 'customer']);

        if ($invoice->amount_received > 0 || $invoice->receipts()->count() > 0 || in_array($invoice->status, ['PAID', 'PART_PAID'], true)) {
            return back()->with('error', "🚫 Disallowed: Invoice {$invoice->invoice_number} has already received payment settlements (".formatINR($invoice->amount_received).'). It cannot be deleted.');
        }

        DB::beginTransaction();
        try {
            $invNo = $invoice->invoice_number;
            $amt = (float) $invoice->total_amount;
            $cust = $invoice->customer;
            $tenantId = $invoice->tenant_id;

            $invoice->delete();

            if ($cust) {
                $cust->decrement('total_revenue', min($amt, (float) $cust->total_revenue));
                $cust->recalculateOutstandingAmount();

                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $cust->id,
                    'activity_type' => 'NOTE',
                    'title' => "Invoice Deleted ({$invNo})",
                    'description' => "Cancelled and deleted Tax Invoice {$invNo} for ".formatINR($amt).'.',
                ]);
            }

            DB::commit();

            return redirect()->route('invoices.index')->with('success', "✓ Invoice {$invNo} has been deleted and customer ledger adjusted.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Invoice deletion failed for #{$invoice->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Invoice deletion failed: '.$e->getMessage());
        }
    }

    public function storeReceipt(Request $request)
    {
        $this->authorize('recordReceipt', Invoice::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        if ($request->has('invoice_id')) {
            $request->merge([
                'invoice_id' => $this->resolveTenantRecordId(Invoice::class, $request->input('invoice_id'), $tenantId),
            ]);
        }

        $validated = $request->validate([
            'invoice_id' => ['required', Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'receipt_date' => 'required|date',
            'amount_received' => 'required|numeric|min:0.01',
            'payment_mode' => 'required|string|max:100',
            'reference_number' => 'nullable|string|max:100',
            'remarks' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $inv = Invoice::where('tenant_id', $tenantId)
                ->where('id', $validated['invoice_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('recordReceipt', [Invoice::class, $inv]);

            $amt = round((float) $validated['amount_received'], 2);
            $cust = Customer::where('tenant_id', $tenantId)
                ->where('id', $inv->customer_id)
                ->lockForUpdate()
                ->firstOrFail();

            $adjBalance = $inv->adjusted_balance_due;
            if ($amt > round($adjBalance, 2)) {
                DB::rollBack();

                return back()->with('error', '🚫 Disallowed: Receipt amount ('.formatINR($amt).') exceeds the invoice balance due ('.formatINR($adjBalance).") on {$inv->invoice_number}.");
            }

            $receiptNumber = $this->generateNextReceiptNumber('RCP', $tenantId);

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

            $newReceived = round((float) $inv->amount_received + $amt, 2);
            $inv->amount_received = $newReceived;
            $inv->syncAdjustedBalances();

            $cust->recalculateOutstandingAmount();

            if ($inv->is_settled) {
                FollowupTask::where('tenant_id', $tenantId)
                    ->where('customer_id', $cust->id)
                    ->where('status', 'PENDING')
                    ->where('type', 'PAYMENT_FOLLOWUP')
                    ->where(function ($sq) use ($inv) {
                        $sq->where('pending_item', 'like', "%{$inv->invoice_number}%")
                            ->orWhere('reason', 'like', "%{$inv->invoice_number}%")
                            ->orWhere('related_entity_id', $inv->id);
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

            return redirect()->route('invoices.index')->with('success', '✓ Payment of '.formatINR($amt)." recorded against {$inv->invoice_number}!");
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404, 'Invoice or Customer record not found.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Payment receipt creation failed: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Payment receipt recording failed: '.$e->getMessage());
        }
    }

    public function downloadPdf(Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $invoice->load(['customer', 'salesOrder', 'commercialShipment', 'items.product', 'invoiceDocument.activeVersion']);

        $activeFilePath = $invoice->invoiceDocument?->activeVersion?->file_path;
        $safeFilename = sanitizeDownloadFilename('Tax_Invoice_'.$invoice->invoice_number.'.pdf', 'Tax_Invoice.pdf');

        if ($activeFilePath) {
            $safePath = normalizeSafeStoragePath($activeFilePath);
            if ($safePath !== null) {
                $disk = resolveStorageDiskForFile($safePath);
                if (Storage::disk($disk)->exists($safePath)) {
                    $stream = Storage::disk($disk)->readStream($safePath);

                    return response()->stream(function () use ($stream) {
                        fpassthru($stream);
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }, 200, [
                        'Content-Type' => 'application/pdf',
                        'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }
            }
        }

        $doc = $this->documentService->generateAndStoreInvoicePdf($invoice);
        if ($doc && $doc->activeVersion) {
            $safePath = normalizeSafeStoragePath($doc->activeVersion->file_path);
            if ($safePath !== null) {
                $disk = resolveStorageDiskForFile($safePath);
                if (Storage::disk($disk)->exists($safePath)) {
                    $stream = Storage::disk($disk)->readStream($safePath);

                    return response()->stream(function () use ($stream) {
                        fpassthru($stream);
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }, 200, [
                        'Content-Type' => 'application/pdf',
                        'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }
            }
        }

        $pdf = Pdf::loadView('invoices.pdf', compact('invoice'))->setPaper('a4', 'portrait');

        return $pdf->stream($safeFilename);
    }

    private function normalizeInvoiceInputIdentifiers(Request $request, int $tenantId): void
    {
        $updates = [];

        if ($request->has('customer_id')) {
            $updates['customer_id'] = $this->resolveTenantRecordId(Customer::class, $request->input('customer_id'), $tenantId);
        }
        if ($request->has('sales_order_id')) {
            $updates['sales_order_id'] = $this->resolveTenantRecordId(SalesOrder::class, $request->input('sales_order_id'), $tenantId);
        }
        if ($request->has('commercial_shipment_id')) {
            $updates['commercial_shipment_id'] = $this->resolveTenantRecordId(CommercialShipment::class, $request->input('commercial_shipment_id'), $tenantId);
        }
        if ($request->has('salesperson_id')) {
            $updates['salesperson_id'] = $this->resolveTenantRecordId(User::class, $request->input('salesperson_id'), $tenantId);
        }

        if (is_array($request->input('items'))) {
            $items = $request->input('items');
            foreach ($items as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (array_key_exists('product_id', $item)) {
                    $items[$idx]['product_id'] = $this->resolveTenantRecordId(Product::class, $item['product_id'], $tenantId);
                }
                if (array_key_exists('order_id', $item)) {
                    $items[$idx]['order_id'] = $this->resolveTenantRecordId(SalesOrder::class, $item['order_id'], $tenantId);
                }
            }
            $updates['items'] = $items;
        }

        if (! empty($updates)) {
            $request->merge($updates);
        }
    }

    private function resolveTenantRecordId(string $modelClass, mixed $identifier, int $tenantId): mixed
    {
        if ($identifier === null || $identifier === '') {
            return null;
        }

        $raw = trim((string) $identifier);
        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            $resolvedId = $modelClass::where('tenant_id', $tenantId)
                ->where('public_id', $raw)
                ->value('id');

            return $resolvedId !== null ? (int) $resolvedId : -1;
        }

        return $identifier;
    }

    private function generateNextReceiptNumber(string $prefix, int $tenantId): string
    {
        $base = $prefix.'-'.date('Ymd').'-';
        $existing = PaymentReceipt::where('tenant_id', $tenantId)
            ->where('receipt_number', 'like', $base.'%')
            ->pluck('receipt_number');

        $maxSeq = 0;
        foreach ($existing as $num) {
            if (preg_match('/^'.preg_quote($base, '/').'(\d+)$/', $num, $m)) {
                $val = (int) $m[1];
                if ($val > $maxSeq) {
                    $maxSeq = $val;
                }
            }
        }

        $seq = max($maxSeq + 1, $existing->count() + 1);
        do {
            $candidate = $base.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $seq++;
        } while (PaymentReceipt::where('tenant_id', $tenantId)->where('receipt_number', $candidate)->exists());

        return $candidate;
    }
}
