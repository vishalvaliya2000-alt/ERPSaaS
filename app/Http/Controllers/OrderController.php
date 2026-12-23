<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\DocumentTransactionService;
use App\Services\ReorderOpportunityService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    use AuthorizesRequests;

    protected DocumentTransactionService $documentService;

    public function __construct(DocumentTransactionService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', SalesOrder::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $search = trim((string) $request->query('q', ''));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $customerFilter = trim((string) $request->query('customer', ''));

        // Tenant-wide KPI aggregates (independent of current page)
        $allOrdersForMetrics = SalesOrder::with('items')->get();
        $totalOrdersCount = $allOrdersForMetrics->count();
        $pendingOrdersCount = $allOrdersForMetrics->filter(
            fn ($o) => (float) $o->items->sum('shipped_qty') == 0 && (float) $o->items->sum('order_qty') > 0 && $o->status !== 'COMPLETED'
        )->count();
        $partialOrdersCount = $allOrdersForMetrics->filter(
            fn ($o) => (float) $o->items->sum('shipped_qty') > 0 && (float) $o->items->sum('balance_qty') > 0 && $o->status !== 'COMPLETED'
        )->count();
        $completedOrdersCount = $allOrdersForMetrics->filter(
            fn ($o) => ((float) $o->items->sum('balance_qty') <= 0 && (float) $o->items->sum('order_qty') > 0) || $o->status === 'COMPLETED'
        )->count();

        $totalCommittedValue = (float) $allOrdersForMetrics->sum('total_amount');
        $totalCommittedQty = (float) $allOrdersForMetrics->reduce(fn ($carry, $o) => $carry + $o->items->sum('order_qty'), 0);
        $totalShippedQty = (float) $allOrdersForMetrics->reduce(fn ($carry, $o) => $carry + $o->items->sum('shipped_qty'), 0);
        $totalPendingQty = (float) $allOrdersForMetrics->reduce(fn ($carry, $o) => $carry + $o->items->sum('balance_qty'), 0);
        $overallFulfillmentPct = $totalCommittedQty > 0 ? round(($totalShippedQty / $totalCommittedQty) * 100, 1) : 0;

        $query = SalesOrder::with([
            'customer',
            'salesperson',
            'items.product',
            'shipments.items',
            'invoices',
            'paymentReceipts',
            'revisions',
            'poDocument.activeVersion',
        ])
            ->orderByDesc('order_date')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('po_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('company_name', 'like', "%{$search}%")
                            ->orWhere('city', 'like', "%{$search}%")
                            ->orWhere('state', 'like', "%{$search}%")
                            ->orWhere('customer_code', 'like', "%{$search}%");
                    })
                    ->orWhereHas('items.product', function ($pq) use ($search) {
                        $pq->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($customerFilter !== '') {
            $resolvedCustomerId = $this->resolveTenantRecordId(Customer::class, $customerFilter, $tenantId);
            if ($resolvedCustomerId !== null) {
                $query->where('customer_id', (int) $resolvedCustomerId);
            }
        }

        if ($status === 'PENDING') {
            $query->where('status', '!=', 'COMPLETED')
                ->whereHas('items', fn ($iq) => $iq->where('order_qty', '>', 0))
                ->whereDoesntHave('items', fn ($iq) => $iq->where('shipped_qty', '>', 0));
        } elseif ($status === 'PARTIAL') {
            $query->where('status', '!=', 'COMPLETED')
                ->whereHas('items', fn ($iq) => $iq->where('shipped_qty', '>', 0))
                ->whereHas('items', fn ($iq) => $iq->where('balance_qty', '>', 0));
        } elseif ($status === 'COMPLETED') {
            $query->where(function ($cq) {
                $cq->where('status', 'COMPLETED')
                    ->orWhere(function ($iq) {
                        $iq->whereHas('items', fn ($sub) => $sub->where('order_qty', '>', 0))
                            ->whereDoesntHave('items', fn ($sub) => $sub->where('balance_qty', '>', 0));
                    });
            });
        }

        $orders = $query->paginate(15)->withQueryString();

        $customers = Customer::orderBy('company_name')->get();
        $products = Product::where('is_active', true)->orderBy('product_name')->get();
        $salespeople = auth()->user()?->isAdmin()
            ? User::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'public_id', 'name'])
            : collect();

        return view('orders.index', compact(
            'orders',
            'customers',
            'products',
            'salespeople',
            'search',
            'status',
            'customerFilter',
            'totalOrdersCount',
            'pendingOrdersCount',
            'partialOrdersCount',
            'completedOrdersCount',
            'totalCommittedValue',
            'totalCommittedQty',
            'totalShippedQty',
            'totalPendingQty',
            'overallFulfillmentPct'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', SalesOrder::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $this->normalizeOrderInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'po_number' => 'required|string|max:100',
            'order_date' => 'required|date',
            'payment_terms' => 'nullable|string|max:100',
            'advance_required' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'po_document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:25600',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.order_qty' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0.01',
        ]);

        $salespersonId = auth()->id();
        if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
            $salespersonId = (int) $validated['salesperson_id'];
        }

        DB::beginTransaction();
        try {
            $totalOrderVal = 0;
            foreach ($validated['items'] as $it) {
                $totalOrderVal += ((float) $it['order_qty'] * (float) $it['rate']);
            }

            $poNumber = trim($validated['po_number']);
            $orderNo = $poNumber;

            if (empty($request->confirm_duplicate)) {
                $duplicateExists = SalesOrder::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($poNumber) {
                        $q->where('po_number', $poNumber)->orWhere('order_number', $poNumber);
                    })
                    ->exists();

                if ($duplicateExists) {
                    DB::rollBack();

                    return back()
                        ->withInput()
                        ->with('error', "A Sales Order with this PO Number ({$poNumber}) already exists. To proceed anyway, please check 'Confirm Duplicate' and submit again.")
                        ->with('requires_duplicate_confirmation', true);
                }
            }

            // Generate sequential unique order_number without rand() collisions
            if (SalesOrder::where('tenant_id', $tenantId)->where('order_number', $orderNo)->exists()) {
                $orderNo = $this->generateUniqueOrderSuffix($poNumber, $tenantId);
            }

            $advanceRequired = (float) ($validated['advance_required'] ?? 0);
            $initialStatus = $advanceRequired > 0 ? 'ADVANCE_PENDING' : 'CONFIRMED';

            $order = SalesOrder::create([
                'tenant_id' => $tenantId,
                'salesperson_id' => $salespersonId,
                'order_number' => $orderNo,
                'po_number' => $poNumber,
                'po_date' => Carbon::parse($validated['order_date']),
                'customer_id' => $validated['customer_id'],
                'order_date' => Carbon::parse($validated['order_date']),
                'subtotal' => $totalOrderVal,
                'tax_amount' => 0,
                'total_amount' => $totalOrderVal,
                'advance_required' => $advanceRequired,
                'advance_received' => 0,
                'balance_amount' => $totalOrderVal,
                'payment_terms' => $validated['payment_terms'] ?? '30 Days Credit',
                'status' => $initialStatus,
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($validated['items'] as $itemData) {
                $qty = (float) $itemData['order_qty'];
                $rate = (float) $itemData['rate'];
                $itemVal = $qty * $rate;

                SalesOrderItem::create([
                    'tenant_id' => $tenantId,
                    'sales_order_id' => $order->id,
                    'product_id' => $itemData['product_id'],
                    'order_qty' => $qty,
                    'rate' => $rate,
                    'order_value' => $itemVal,
                    'shipped_qty' => 0,
                    'balance_qty' => $qty,
                    'status' => 'PENDING',
                ]);
            }

            if ($request->hasFile('po_document')) {
                $this->documentService->attachCustomerPo(
                    $order,
                    $request->file('po_document'),
                    $validated['notes'] ?? null
                );
            }

            $cust = Customer::where('tenant_id', $tenantId)->findOrFail($validated['customer_id']);
            $cust->update(['last_order_date' => $order->order_date]);

            FollowupTask::create([
                'tenant_id' => $tenantId,
                'customer_id' => $cust->id,
                'type' => 'SALES_FOLLOWUP',
                'reason' => "New Purchase Order {$order->order_number} received for ".formatINR($totalOrderVal),
                'priority' => 'HIGH',
                'due_date' => Carbon::now()->addDays(2),
                'status' => 'PENDING',
                'pending_item' => 'Batch packaging & quality clearance',
                'next_action' => 'Check production inventory readiness and schedule first partial dispatch',
            ]);

            ActivityLog::create([
                'tenant_id' => $tenantId,
                'customer_id' => $cust->id,
                'activity_type' => 'NOTE',
                'title' => "Purchase Order Received ({$order->order_number})",
                'description' => 'Total order value: '.formatINR($totalOrderVal).' with '.count($validated['items']).' product line item(s).',
            ]);

            DB::commit();

            try {
                app(ReorderOpportunityService::class)->evaluateForOrder($order);
            } catch (\Throwable $reorderErr) {
                Log::warning('Non-critical reorder evaluation failed after order store: '.$reorderErr->getMessage(), [
                    'order_id' => $order->id,
                ]);
            }

            return redirect()->route('orders.index')->with('success', "✓ Sales Order {$order->order_number} created successfully with ".count($validated['items']).' item(s)!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create sales order: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to create sales order: '.$e->getMessage());
        }
    }

    public function update(Request $request, SalesOrder $order)
    {
        $this->authorize('update', $order);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $order->load(['items.product', 'shipments', 'invoices']);

        if ($order->isFullyDelivered() || $order->status === 'COMPLETED') {
            return back()->with('error', "🚫 Disallowed: Purchase Order {$order->order_number} has already been FULLY DELIVERED. It cannot be edited.");
        }

        $this->normalizeOrderInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'po_number' => 'required|string|max:100',
            'order_date' => 'required|date',
            'payment_terms' => 'nullable|string|max:100',
            'advance_required' => 'nullable|numeric|min:0',
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'revision_reason' => 'nullable|string|max:500',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer',
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.order_qty' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0.01',
        ]);

        DB::beginTransaction();
        try {
            $revisionReason = trim($request->input('revision_reason') ?? '');
            if (empty($revisionReason)) {
                $revisionReason = 'Order amendment / terms revision';
            }

            $user = auth()->user();
            $userName = $user ? $user->name : 'Administrator';
            $userId = $user ? $user->id : null;

            $order->createRevisionSnapshot($revisionReason, $userName, $userId);

            $totalOrderVal = 0;
            foreach ($validated['items'] as $it) {
                $totalOrderVal += ((float) $it['order_qty'] * (float) $it['rate']);
            }

            $newAdvReq = isset($validated['advance_required']) ? (float) $validated['advance_required'] : (float) $order->advance_required;
            $newBal = max(0, $totalOrderVal - (float) $order->advance_received);
            $newStatus = $order->status;
            if ($newStatus === 'ADVANCE_PENDING' && ($newAdvReq <= 0 || (float) $order->advance_received >= $newAdvReq)) {
                $newStatus = 'CONFIRMED';
            } elseif ($newStatus === 'CONFIRMED' && $newAdvReq > 0 && (float) $order->advance_received < $newAdvReq) {
                $newStatus = 'ADVANCE_PENDING';
            }

            $orderUpdate = [
                'po_number' => $validated['po_number'],
                'po_date' => Carbon::parse($validated['order_date']),
                'order_date' => Carbon::parse($validated['order_date']),
                'subtotal' => $totalOrderVal,
                'total_amount' => $totalOrderVal,
                'advance_required' => $newAdvReq,
                'balance_amount' => $newBal,
                'status' => $newStatus,
                'payment_terms' => $validated['payment_terms'] ?? '30 Days Credit',
                'notes' => $validated['notes'] ?? null,
            ];

            if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
                $orderUpdate['salesperson_id'] = (int) $validated['salesperson_id'];
            }

            $order->update($orderUpdate);

            $existingItemMap = $order->items->keyBy('id');
            $submittedItemIds = [];

            foreach ($validated['items'] as $itemData) {
                $itemId = $itemData['id'] ?? null;
                $pId = $itemData['product_id'];
                $qty = (float) $itemData['order_qty'];
                $rate = (float) $itemData['rate'];

                if ($itemId && isset($existingItemMap[$itemId])) {
                    $existing = $existingItemMap[$itemId];
                    $shipped = (float) $existing->shipped_qty;

                    if ($qty < $shipped) {
                        DB::rollBack();

                        return back()->with('error', "🚫 Order quantity ({$qty} KG) cannot be lower than the already dispatched quantity ({$shipped} KG) for {$existing->product?->product_name}.");
                    }

                    $balance = max(0, $qty - $shipped);
                    $status = $balance <= 0 ? 'COMPLETED' : ($shipped > 0 ? 'PARTIAL' : 'PENDING');

                    $existing->update([
                        'product_id' => $pId,
                        'order_qty' => $qty,
                        'rate' => $rate,
                        'order_value' => $qty * $rate,
                        'balance_qty' => $balance,
                        'status' => $status,
                    ]);

                    $submittedItemIds[] = $existing->id;
                } else {
                    $newItem = SalesOrderItem::create([
                        'tenant_id' => $tenantId,
                        'sales_order_id' => $order->id,
                        'product_id' => $pId,
                        'order_qty' => $qty,
                        'rate' => $rate,
                        'order_value' => $qty * $rate,
                        'shipped_qty' => 0,
                        'balance_qty' => $qty,
                        'status' => 'PENDING',
                    ]);

                    $submittedItemIds[] = $newItem->id;
                }
            }

            foreach ($order->items as $it) {
                if (! in_array($it->id, $submittedItemIds)) {
                    if ($it->shipped_qty > 0) {
                        DB::rollBack();

                        return back()->with('error', "🚫 Cannot delete line item for {$it->product?->product_name} because {$it->shipped_qty} KG has already been dispatched.");
                    }
                    $it->delete();
                }
            }

            $totalShipped = $order->items()->sum('shipped_qty');
            $totalBalance = $order->items()->sum('balance_qty');
            $newOrderStatus = $totalShipped <= 0 ? $newStatus : ($totalBalance <= 0 ? 'COMPLETED' : 'PARTIALLY_DISPATCHED');
            $order->update(['status' => $newOrderStatus]);

            ActivityLog::create([
                'tenant_id' => $tenantId,
                'customer_id' => $order->customer_id,
                'activity_type' => 'NOTE',
                'title' => "Purchase Order Revised to Rev {$order->revision_number} ({$order->order_number})",
                'description' => "Reason: {$revisionReason} | Updated order value: ".formatINR($totalOrderVal).' with '.count($validated['items']).' line item(s).',
            ]);

            DB::commit();

            try {
                app(ReorderOpportunityService::class)->evaluateForOrder($order->fresh());
            } catch (\Throwable $reorderErr) {
                Log::warning('Non-critical reorder evaluation failed after order update: '.$reorderErr->getMessage(), [
                    'order_id' => $order->id,
                ]);
            }

            return redirect()->route('orders.index')->with('success', "✓ Purchase Order {$order->order_number} revised to Rev {$order->revision_number} successfully! (Previous version safely archived to history)");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update sales order #{$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to update order: '.$e->getMessage());
        }
    }

    public function revisions(SalesOrder $order)
    {
        $this->authorize('view', $order);

        $order->load(['customer', 'items.product', 'revisions']);

        return response()->json([
            'order_public_id' => $order->public_id,
            'order_number' => $order->order_number,
            'po_number' => $order->po_number,
            'current_revision' => (int) ($order->revision_number ?? 0),
            'current' => [
                'revision_number' => (int) ($order->revision_number ?? 0),
                'last_revised_at' => $order->last_revised_at ? $order->last_revised_at->format('d M Y, h:i A') : null,
                'last_revision_reason' => $order->last_revision_reason,
                'total_amount' => (float) $order->total_amount,
                'total_qty' => (float) $order->items->sum('order_qty'),
                'status' => $order->status,
                'payment_terms' => $order->payment_terms,
                'notes' => $order->notes,
                'items' => $order->items->map(fn ($it) => [
                    'product_key' => $it->product?->public_id ?? (string) $it->product_id,
                    'product_name' => $it->product?->product_name ?? 'N/A',
                    'product_code' => $it->product?->product_code ?? '',
                    'order_qty' => (float) $it->order_qty,
                    'rate' => (float) $it->rate,
                    'order_value' => (float) $it->order_value,
                    'shipped_qty' => (float) $it->shipped_qty,
                    'balance_qty' => (float) $it->balance_qty,
                ]),
            ],
            'history' => $order->revisions->map(function ($rev) {
                $snapshot = is_array($rev->snapshot) ? $rev->snapshot : [];
                if (isset($snapshot['items']) && is_array($snapshot['items'])) {
                    $productPublicIds = Product::whereIn('id', collect($snapshot['items'])->pluck('product_id')->filter()->unique())
                        ->pluck('public_id', 'id');

                    $snapshot['items'] = collect($snapshot['items'])->map(function ($item) use ($productPublicIds) {
                        $pid = $item['product_id'] ?? null;
                        $item['product_key'] = $pid && isset($productPublicIds[$pid]) ? $productPublicIds[$pid] : (string) ($pid ?? '');
                        unset($item['id'], $item['product_id']);

                        return $item;
                    })->all();
                }
                unset($snapshot['customer_id']);

                return [
                    'rev_key' => 'rev-'.$rev->revision_number,
                    'revision_number' => $rev->revision_number,
                    'revision_reason' => $rev->revision_reason,
                    'revised_by_name' => $rev->revised_by_name,
                    'created_at' => $rev->created_at ? $rev->created_at->format('d M Y, h:i A') : null,
                    'snapshot' => $snapshot,
                ];
            }),
        ]);
    }

    public function destroy(SalesOrder $order)
    {
        $this->authorize('delete', $order);

        $order->load(['items', 'shipments', 'invoices']);

        if ($order->isFullyDelivered() || $order->status === 'COMPLETED') {
            return back()->with('error', "🚫 Disallowed: Purchase Order {$order->order_number} has already been FULLY DELIVERED. It cannot be deleted.");
        }

        if ($order->shipments()->count() > 0) {
            return back()->with('error', "🚫 Disallowed: Cannot delete PO {$order->order_number} because {$order->shipments()->count()} shipment(s) have already been dispatched against it.");
        }

        if ($order->invoices()->count() > 0) {
            return back()->with('error', "🚫 Disallowed: Cannot delete PO {$order->order_number} because tax invoice(s) have already been issued against it.");
        }

        if ((float) $order->advance_received > 0 || $order->advanceReceipts()->count() > 0) {
            return back()->with('error', "🚫 Disallowed: Cannot delete PO {$order->order_number} because an advance payment of ".formatINR($order->advance_received).' has already been recorded against it.');
        }

        DB::beginTransaction();
        try {
            $orderNo = $order->order_number;
            $custId = $order->customer_id;
            $tenantId = $order->tenant_id;

            $order->items()->delete();
            $order->delete();

            ActivityLog::create([
                'tenant_id' => $tenantId,
                'customer_id' => $custId,
                'activity_type' => 'NOTE',
                'title' => "Purchase Order Deleted ({$orderNo})",
                'description' => 'Cancelled / deleted Purchase Order record.',
            ]);

            DB::commit();

            return redirect()->route('orders.index')->with('success', "✓ Purchase Order {$orderNo} has been deleted.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete sales order #{$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete order: '.$e->getMessage());
        }
    }

    public function recordAdvance(Request $request, SalesOrder $order)
    {
        $this->authorize('recordAdvance', $order);

        $order->load(['customer', 'invoices']);

        if (! $request->has('amount_received') && $request->has('amount')) {
            $request->merge(['amount_received' => $request->input('amount')]);
        }

        $validated = $request->validate([
            'amount_received' => 'required|numeric|min:0.01',
            'payment_mode' => 'required|string|max:100',
            'reference_number' => 'nullable|string|max:100',
            'receipt_date' => 'required|date',
            'remarks' => 'nullable|string|max:500',
        ]);

        $amt = (float) $validated['amount_received'];
        $remainingContractBalance = max(0, (float) $order->total_amount - (float) $order->advance_received);

        if ($amt > ($remainingContractBalance + 0.01)) {
            return back()->with('error', '🚫 Disallowed: Advance amount ('.formatINR($amt).') exceeds remaining contract balance ('.formatINR($remainingContractBalance).") on PO {$order->order_number}.");
        }

        DB::beginTransaction();
        try {
            $receipt = $order->recordAdvance(
                $amt,
                $validated['payment_mode'],
                $validated['reference_number'] ?? null,
                $validated['remarks'] ?? null,
                $validated['receipt_date']
            );

            $cust = $order->customer;
            if ($cust) {
                $cust->recalculateOutstandingAmount();
            }

            DB::commit();

            return back()->with('success', '✓ Advance payment of '.formatINR($amt)." recorded against PO {$order->order_number} via {$receipt->payment_mode} (Ref: {$receipt->receipt_number})!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to record advance on sales order #{$order->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to record advance: '.$e->getMessage());
        }
    }

    private function normalizeOrderInputIdentifiers(Request $request, int $tenantId): void
    {
        $updates = [];

        if ($request->has('customer_id')) {
            $updates['customer_id'] = $this->resolveTenantRecordId(Customer::class, $request->input('customer_id'), $tenantId);
        }

        if ($request->has('salesperson_id')) {
            $updates['salesperson_id'] = $this->resolveTenantRecordId(User::class, $request->input('salesperson_id'), $tenantId);
        }

        if (is_array($request->input('items'))) {
            $items = $request->input('items');
            foreach ($items as $idx => $item) {
                if (is_array($item) && array_key_exists('product_id', $item)) {
                    $items[$idx]['product_id'] = $this->resolveTenantRecordId(Product::class, $item['product_id'], $tenantId);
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

    private function generateUniqueOrderSuffix(string $basePo, int $tenantId): string
    {
        $existingNumbers = SalesOrder::where('tenant_id', $tenantId)
            ->where('order_number', 'like', $basePo.'-%')
            ->pluck('order_number');

        $maxSeq = 0;
        foreach ($existingNumbers as $num) {
            if (preg_match('/^'.preg_quote($basePo, '/').'-(\d+)$/', $num, $m)) {
                $val = (int) $m[1];
                if ($val > $maxSeq) {
                    $maxSeq = $val;
                }
            }
        }

        $seq = $maxSeq + 1;
        do {
            $candidate = $basePo.'-'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
            $seq++;
        } while (SalesOrder::where('tenant_id', $tenantId)->where('order_number', $candidate)->exists());

        return $candidate;
    }
}
