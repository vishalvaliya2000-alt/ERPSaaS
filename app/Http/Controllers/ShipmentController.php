<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\Customer;
use App\Models\DocumentVersion;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Services\DocumentTransactionService;
use App\Services\ReorderOpportunityService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShipmentController extends Controller
{
    protected DocumentTransactionService $documentService;

    public function __construct(DocumentTransactionService $documentService)
    {
        $this->documentService = $documentService;
    }

    public function index(Request $request)
    {
        Gate::authorize('viewAny', CommercialShipment::class);

        $tenantId = TenantManager::getTenantId();
        $search = trim((string) $request->input('search', $request->input('q', '')));
        $statusFilter = strtoupper(trim((string) $request->input('status', 'ALL')));
        $customerFilterRaw = trim((string) $request->input('customer_id', ''));

        $resolvedCustomer = null;
        if ($customerFilterRaw !== '' && strtoupper($customerFilterRaw) !== 'ALL') {
            $resolvedCustomer = $this->resolveCustomerFromInput($customerFilterRaw, $tenantId);
        }

        // Accurate status counts across tenant shipments (single GROUP BY query)
        $rawStatusCounts = CommercialShipment::query()
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $statusCounts = [
            'ALL' => (int) $rawStatusCounts->sum(),
            'SCHEDULED' => (int) ($rawStatusCounts['SCHEDULED'] ?? 0),
            'DISPATCHED' => (int) ($rawStatusCounts['DISPATCHED'] ?? 0),
            'IN_TRANSIT' => (int) ($rawStatusCounts['IN_TRANSIT'] ?? 0),
            'DELIVERED' => (int) ($rawStatusCounts['DELIVERED'] ?? 0),
        ];

        $query = CommercialShipment::with([
            'salesOrder.customer',
            'items.salesOrderItem.product',
            'items.salesOrderItem.salesOrder.customer',
            'lrDocument.activeVersion',
            'lrDocument.versions',
            'invoices',
            'transporterAccount',
        ]);

        if ($statusFilter !== '' && $statusFilter !== 'ALL') {
            $query->where('status', $statusFilter);
        }

        if ($resolvedCustomer) {
            $custId = $resolvedCustomer->id;
            $query->where(function ($q) use ($custId) {
                $q->whereHas('salesOrder', fn ($sq) => $sq->where('customer_id', $custId))
                    ->orWhereHas('items.salesOrderItem.salesOrder', fn ($sq) => $sq->where('customer_id', $custId));
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('lr_number', 'like', "%{$search}%")
                    ->orWhere('shipment_number', 'like', "%{$search}%")
                    ->orWhere('transporter', 'like', "%{$search}%")
                    ->orWhere('vehicle_number', 'like', "%{$search}%")
                    ->orWhere('destination', 'like', "%{$search}%")
                    ->orWhereHas('transporterAccount', fn ($tq) => $tq->where('transporter_name', 'like', "%{$search}%"))
                    ->orWhereHas('salesOrder', fn ($oq) => $oq->where('order_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%")))
                    ->orWhereHas('items.salesOrderItem.salesOrder', fn ($oq) => $oq->where('order_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%")))
                    ->orWhereHas('items.salesOrderItem.product', fn ($pq) => $pq->where('product_name', 'like', "%{$search}%"))
                    ->orWhereHas('invoices', fn ($iq) => $iq->where('invoice_number', 'like', "%{$search}%"));
            });
        }

        $shipments = $query->orderByDesc('shipment_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        // Fetch all open orders with their pending line items (> 0 KG)
        $openOrders = SalesOrder::with(['customer', 'items' => function ($q) {
            $q->where('balance_qty', '>', 0)->with('product');
        }])
            ->whereHas('items', function ($q) {
                $q->where('balance_qty', '>', 0);
            })
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->get();

        // Flat list of all unshipped order items for multi-PO selection
        $availableItems = [];
        foreach ($openOrders as $order) {
            foreach ($order->items as $it) {
                $availableItems[] = [
                    'id' => $it->id,
                    'order_public_id' => $order->public_id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer->company_name ?? 'Client',
                    'product_name' => $it->product->product_name ?? 'Product',
                    'balance_qty' => (float) $it->balance_qty,
                    'rate' => (float) $it->rate,
                    'label' => "{$order->order_number} (".($order->customer->company_name ?? 'Client').') · '.($it->product->product_name ?? 'Product').' [Bal: '.number_format((float) $it->balance_qty)." KG @ ₹{$it->rate}]",
                ];
            }
        }

        $transporters = Transporter::where('is_active', true)->orderBy('transporter_name')->get();
        $customers = Customer::orderBy('company_name')->get(['id', 'public_id', 'company_name']);
        $invoicesList = Invoice::with('customer')
            ->orderByDesc('invoice_date')
            ->get(['id', 'public_id', 'invoice_number', 'customer_id', 'commercial_shipment_id', 'total_amount', 'invoice_date']);

        return view('shipments.index', compact(
            'shipments',
            'openOrders',
            'availableItems',
            'transporters',
            'customers',
            'invoicesList',
            'statusCounts',
            'search',
            'statusFilter',
            'resolvedCustomer'
        ));
    }

    public function store(Request $request)
    {
        Gate::authorize('create', CommercialShipment::class);

        $tenantId = TenantManager::getTenantId();
        $targetStatus = strtoupper((string) $request->input('status', 'DISPATCHED'));
        $isScheduled = ($targetStatus === 'SCHEDULED');

        $resolvedTransporter = $this->resolveTransporterForRequest($request, $tenantId);
        $resolvedInvoices = $this->resolveInvoicesForRequest($request, $tenantId);

        $validated = $request->validate([
            'transporter' => ($isScheduled || $resolvedTransporter) ? 'nullable|string|max:100' : 'required|string|max:100',
            'transporter_id' => $this->transporterIdValidationRules($request, $tenantId),
            'sales_order_id' => [
                'nullable',
                Rule::exists('sales_orders', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'lr_number' => [
                $isScheduled ? 'nullable' : 'required',
                'string',
                'max:100',
                Rule::unique('commercial_shipments', 'lr_number')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'vehicle_number' => 'nullable|string|max:50',
            'destination' => 'nullable|string|max:255',
            'shipment_date' => 'required|date',
            'freight_payment_type' => 'required|in:TO_PAY,PAID',
            'freight_amount' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|max:40',
            'notes' => 'nullable|string',
            'lr_document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,gif|max:25600',
            'items' => 'required|array|min:1',
            'items.*.sales_order_item_id' => [
                'required',
                Rule::exists('sales_order_items', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'items.*.quantity' => 'required|numeric|min:0.01',
        ], [
            'lr_number.unique' => "🚫 Disallowed: LR / Bilty Number ':input' is already registered for an existing commercial shipment. Each LR must be unique.",
        ]);

        // Resolve transporter name & id consistently
        $transporterId = $resolvedTransporter?->id;
        if ($resolvedTransporter) {
            $transporterName = $resolvedTransporter->transporter_name;
        } else {
            $rawName = trim((string) ($validated['transporter'] ?? ''));
            if ($rawName !== '') {
                $matched = Transporter::where('tenant_id', $tenantId)
                    ->whereRaw('LOWER(transporter_name) = ?', [strtolower($rawName)])
                    ->first();
                if ($matched) {
                    $transporterId = $matched->id;
                    $transporterName = $matched->transporter_name;
                } else {
                    $transporterName = $rawName;
                }
            } else {
                $transporterName = $isScheduled ? 'TBD (To Be Decided)' : 'Direct Factory Handover';
            }
        }

        DB::beginTransaction();
        try {
            $shipmentNumber = 'SHP-'.date('Ymd').'-'.random_int(100, 999);
            $affectedOrderIds = [];
            $totalConsignmentQty = 0;
            $firstOrderId = $validated['sales_order_id'] ?? null;
            $freightAmount = $request->filled('freight_amount')
                ? (float) $validated['freight_amount']
                : (($validated['freight_payment_type'] === 'PAID') ? (float) ($validated['freight_amount'] ?? 0) : 0.0);
            $status = $isScheduled ? 'SCHEDULED' : ($validated['status'] ?? 'DISPATCHED');
            $lrNum = ! empty($validated['lr_number']) ? trim((string) $validated['lr_number']) : null;

            // Pre-validation of all line items (tenant-scoped)
            $orderItemsById = [];
            foreach ($validated['items'] as $itData) {
                $orderItem = SalesOrderItem::with('product', 'salesOrder')
                    ->where('tenant_id', $tenantId)
                    ->findOrFail($itData['sales_order_item_id']);
                $qty = (float) $itData['quantity'];

                if ($qty > (float) $orderItem->balance_qty) {
                    DB::rollBack();

                    return back()->withInput()->with('error', '🚫 Disallowed: Dispatch quantity ('.number_format($qty, 2).' KG) exceeds remaining balance ('.number_format((float) $orderItem->balance_qty, 2)." KG) for {$orderItem->product->product_name} on PO {$orderItem->salesOrder->order_number}.");
                }

                $orderItemsById[$orderItem->id] = $orderItem;
            }

            // Create Master Commercial Shipment
            $shipment = CommercialShipment::create([
                'tenant_id' => $tenantId,
                'shipment_number' => $shipmentNumber,
                'sales_order_id' => $firstOrderId,
                'shipment_date' => Carbon::parse($validated['shipment_date']),
                'transporter' => $transporterName,
                'transporter_id' => $transporterId,
                'lr_number' => $lrNum,
                'vehicle_number' => $validated['vehicle_number'] ?? null,
                'destination' => $validated['destination'] ?? 'Customer Godown',
                'delivery_type' => 'Door Delivery',
                'freight_payment_type' => $validated['freight_payment_type'],
                'freight_amount' => $freightAmount,
                'status' => $status,
                'notes' => $validated['notes'] ?? null,
                'proof_document_url' => null,
            ]);

            // Create line items and deduct from respective POs
            foreach ($validated['items'] as $itData) {
                $orderItem = $orderItemsById[$itData['sales_order_item_id']];
                $order = $orderItem->salesOrder;
                $qty = (float) $itData['quantity'];
                $itemVal = $qty * (float) $orderItem->rate;

                if (! $firstOrderId) {
                    $firstOrderId = $order->id;
                }
                $affectedOrderIds[$order->id] = $order;
                $totalConsignmentQty += $qty;

                CommercialShipmentItem::create([
                    'tenant_id' => $tenantId,
                    'commercial_shipment_id' => $shipment->id,
                    'sales_order_item_id' => $orderItem->id,
                    'quantity' => $qty,
                    'unit_value' => $orderItem->rate,
                    'total_value' => $itemVal,
                ]);

                // Deduct balance
                $newShipped = (float) $orderItem->shipped_qty + $qty;
                $newBalance = max(0, (float) $orderItem->balance_qty - $qty);
                $itemStatus = $newBalance <= 0 ? 'COMPLETED' : 'PARTIAL';

                $orderItem->update([
                    'shipped_qty' => $newShipped,
                    'balance_qty' => $newBalance,
                    'status' => $itemStatus,
                ]);
            }

            if ($firstOrderId && (int) $shipment->sales_order_id !== (int) $firstOrderId) {
                $shipment->update(['sales_order_id' => $firstOrderId]);
            }

            // Link selected invoices explicitly if provided
            if ($resolvedInvoices->isNotEmpty()) {
                Invoice::where('tenant_id', $tenantId)
                    ->whereIn('id', $resolvedInvoices->pluck('id'))
                    ->update(['commercial_shipment_id' => $shipment->id]);
            }

            // Update status of all involved Sales Orders
            foreach ($affectedOrderIds as $ord) {
                $remainingBal = (float) $ord->items()->sum('balance_qty');
                $ordStatus = $remainingBal <= 0 ? 'COMPLETED' : 'PARTIALLY_DISPATCHED';
                $ord->update([
                    'status' => $ordStatus,
                    'actual_dispatch_date' => ($remainingBal <= 0 && $status !== 'SCHEDULED') ? Carbon::parse($validated['shipment_date']) : $ord->actual_dispatch_date,
                ]);

                if ($status === 'SCHEDULED') {
                    FollowupTask::create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $ord->customer_id,
                        'type' => 'DISPATCH_SCHEDULE',
                        'reason' => "Scheduled shipment {$shipment->shipment_number} due on ".Carbon::parse($validated['shipment_date'])->format('d M Y')." for PO {$ord->order_number}",
                        'priority' => 'HIGH',
                        'due_date' => Carbon::parse($validated['shipment_date']),
                        'status' => 'PENDING',
                        'pending_item' => 'Vehicle loading & LR generation for '.number_format($totalConsignmentQty).' KG',
                        'next_action' => "Confirm truck placement with {$transporterName} and execute loading at factory",
                    ]);

                    ActivityLog::create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $ord->customer_id,
                        'activity_type' => 'SHIPMENT',
                        'title' => "Shipment Scheduled ({$shipment->shipment_number})",
                        'description' => 'Scheduled dispatch of '.number_format($totalConsignmentQty).' KG on '.Carbon::parse($validated['shipment_date'])->format('d M Y')." against PO {$ord->order_number}.",
                    ]);
                } else {
                    FollowupTask::create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $ord->customer_id,
                        'type' => 'DELIVERY_CONFIRMATION',
                        'reason' => 'Material dispatched under LR '.($shipment->lr_number ?: $shipment->shipment_number)." ({$shipment->transporter}) for PO {$ord->order_number}",
                        'priority' => 'HIGH',
                        'due_date' => Carbon::now()->addDays(3),
                        'status' => 'PENDING',
                        'pending_item' => "Delivery confirmation at {$shipment->destination}",
                        'next_action' => "Follow up with {$shipment->transporter} and confirm arrival with client",
                    ]);

                    ActivityLog::create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $ord->customer_id,
                        'activity_type' => 'SHIPMENT',
                        'title' => 'Consignment Dispatched (LR: '.($shipment->lr_number ?: $shipment->shipment_number).')',
                        'description' => 'Dispatched material under LR '.($shipment->lr_number ?: 'N/A')." via {$shipment->transporter} (".($shipment->freight_payment_type === 'PAID' ? 'Paid Freight: '.formatINR($freightAmount) : 'TO PAY').") against PO {$ord->order_number}.",
                    ]);
                }
            }

            // Attach Transport LR Document cleanly on private storage
            if ($request->hasFile('lr_document')) {
                $this->attachOrReplaceShipmentLr(
                    $shipment,
                    $request->file('lr_document'),
                    $validated['notes'] ?? null
                );
            }

            DB::commit();

            $this->triggerReorderEvaluation($tenantId);

            $successMsg = ($status === 'SCHEDULED')
                ? "📅 Shipment plan {$shipment->shipment_number} scheduled for ".Carbon::parse($validated['shipment_date'])->format('d M Y').' with '.number_format($totalConsignmentQty).' KG across '.count($affectedOrderIds).' PO(s)!'
                : '✓ Consignment '.($shipment->lr_number ?: $shipment->shipment_number).' created successfully ('.($shipment->freight_payment_type === 'PAID' ? 'Freight Paid: '.formatINR($freightAmount) : 'Freight: TO PAY').') with '.count($validated['items']).' item(s) across '.count($affectedOrderIds).' PO(s)!';

            return redirect()->route('shipments.index')->with('success', $successMsg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Shipment creation failed: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['lr_document']),
            ]);

            return back()->withInput()->with('error', 'Shipment creation failed: '.$e->getMessage());
        }
    }

    public function viewLr(CommercialShipment $shipment)
    {
        Gate::authorize('view', $shipment);

        $shipment->loadMissing(['lrDocument.activeVersion', 'lrDocument.versions']);
        $lrDoc = $shipment->lrDocument;
        $lrVersion = $lrDoc?->activeVersion ?? $lrDoc?->versions?->sortByDesc('version_number')->first();
        $rawPath = $lrVersion?->file_path ?? $shipment->proof_document_url;

        $safePath = normalizeSafeStoragePath($rawPath);
        if ($safePath === null) {
            abort(404, 'LR document not found.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'LR document file not found in storage.');
        }

        $allowedMimes = [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $extToMime = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
        ];

        $ext = strtolower((string) pathinfo($safePath, PATHINFO_EXTENSION));
        if ($ext !== '' && ! array_key_exists($ext, $extToMime)) {
            abort(415, 'Unsupported LR document format.');
        }

        $detectedMime = $this->detectStorageMimeType($disk, $safePath);
        if ($detectedMime !== null) {
            if ($detectedMime === 'image/jpg') {
                $detectedMime = 'image/jpeg';
            }

            // Reject dangerous active content or non-allowed non-generic MIME types
            $genericMimes = ['application/octet-stream', 'application/x-empty', 'inode/x-empty'];
            if (! in_array($detectedMime, $genericMimes, true) && ! array_key_exists($detectedMime, $allowedMimes)) {
                // Allow text/plain ONLY as neutral if file is tiny fake content with valid extension? No, reject HTML/SVG/scripts strictly:
                if (in_array($detectedMime, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/x-php', 'application/javascript', 'text/javascript'], true)
                    || ! ($detectedMime === 'text/plain' && isset($extToMime[$ext]))) {
                    abort(415, 'Unsupported LR document MIME type.');
                }
                $detectedMime = null;
            } elseif (in_array($detectedMime, $genericMimes, true)) {
                $detectedMime = null;
            }
        }

        $mime = $detectedMime;
        if ($mime === null) {
            try {
                $diskMime = Storage::disk($disk)->mimeType($safePath);
                if ($diskMime === 'image/jpg') {
                    $diskMime = 'image/jpeg';
                }
                if (is_string($diskMime) && array_key_exists(strtolower($diskMime), $allowedMimes)) {
                    $mime = strtolower($diskMime);
                }
            } catch (\Throwable $e) {
                $mime = null;
            }
        }

        if ($mime === null && $lrVersion?->mime_type) {
            $verMime = strtolower((string) $lrVersion->mime_type);
            if ($verMime === 'image/jpg') {
                $verMime = 'image/jpeg';
            }
            if (array_key_exists($verMime, $allowedMimes)) {
                $mime = $verMime;
            }
        }

        if ($mime === null && isset($extToMime[$ext])) {
            $mime = $extToMime[$ext];
        }

        if ($mime === null || ! array_key_exists($mime, $allowedMimes)) {
            abort(415, 'Unsupported LR document format.');
        }

        $stream = Storage::disk($disk)->readStream($safePath);
        if ($stream === false) {
            abort(404, 'Unable to read LR document stream.');
        }

        $fallbackName = 'LR_'.($shipment->lr_number ?: $shipment->shipment_number).'.'.$allowedMimes[$mime];
        $safeFileName = sanitizeDownloadFilename($lrVersion?->file_name ?: basename($safePath), $fallbackName);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$safeFileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function update(Request $request, CommercialShipment $shipment)
    {
        Gate::authorize('update', $shipment);

        $tenantId = TenantManager::getTenantId();
        $shipment->loadMissing(['salesOrder.customer', 'lrDocument']);

        $wasScheduled = ($shipment->status === 'SCHEDULED');
        $targetStatus = strtoupper((string) $request->input('status', $shipment->status));
        $isNowDispatched = in_array($targetStatus, ['DISPATCHED', 'IN_TRANSIT'], true);

        $resolvedTransporter = $this->resolveTransporterForRequest($request, $tenantId);
        $resolvedInvoices = $this->resolveInvoicesForRequest($request, $tenantId);

        $validated = $request->validate([
            'transporter' => ($isNowDispatched && empty($shipment->transporter) && ! $resolvedTransporter) ? 'required|string|max:100' : 'nullable|string|max:100',
            'transporter_id' => $this->transporterIdValidationRules($request, $tenantId),
            'lr_number' => [
                $isNowDispatched ? 'required' : 'nullable',
                'string',
                'max:100',
                Rule::unique('commercial_shipments', 'lr_number')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId))
                    ->ignore($shipment->id),
            ],
            'vehicle_number' => 'nullable|string|max:50',
            'destination' => 'nullable|string|max:255',
            'shipment_date' => 'required|date',
            'freight_payment_type' => 'required|in:TO_PAY,PAID',
            'freight_amount' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|max:40',
            'notes' => 'nullable|string',
            'lr_document' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,gif|max:25600',
        ], [
            'lr_number.unique' => "🚫 Disallowed: LR / Bilty Number ':input' is already registered for another commercial shipment.",
        ]);

        // Resolve transporter_id and transporter text
        $transporterId = $shipment->transporter_id;
        $transporterName = $shipment->transporter ?: 'TBD (To Be Decided)';

        if ($resolvedTransporter) {
            $transporterId = $resolvedTransporter->id;
            $transporterName = $resolvedTransporter->transporter_name;
        } elseif ($request->has('transporter_id') && empty($request->input('transporter_id'))) {
            $transporterId = null;
            if (! empty($validated['transporter'])) {
                $matched = Transporter::where('tenant_id', $tenantId)
                    ->whereRaw('LOWER(transporter_name) = ?', [strtolower(trim($validated['transporter']))])
                    ->first();
                if ($matched) {
                    $transporterId = $matched->id;
                    $transporterName = $matched->transporter_name;
                } else {
                    $transporterName = trim($validated['transporter']);
                }
            }
        } elseif (! empty($validated['transporter'])) {
            $trimmedName = trim($validated['transporter']);
            $matched = Transporter::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(transporter_name) = ?', [strtolower($trimmedName)])
                ->first();
            if ($matched) {
                $transporterId = $matched->id;
                $transporterName = $matched->transporter_name;
            } else {
                $transporterName = $trimmedName;
                if ($shipment->transporterAccount && strcasecmp($shipment->transporterAccount->transporter_name, $trimmedName) !== 0) {
                    $transporterId = null;
                }
            }
        }

        // Preserve existing freight_amount safely when editing if omitted/null
        if ($request->exists('freight_amount') && $request->input('freight_amount') !== null && $request->input('freight_amount') !== '') {
            $freightAmount = (float) $validated['freight_amount'];
        } else {
            $freightAmount = (float) ($shipment->freight_amount ?? 0);
        }

        DB::beginTransaction();
        try {
            $newStatus = $validated['status'] ?? $shipment->status;

            $shipment->update([
                'transporter' => $transporterName,
                'transporter_id' => $transporterId,
                'lr_number' => ! empty($validated['lr_number']) ? trim((string) $validated['lr_number']) : $shipment->lr_number,
                'vehicle_number' => $validated['vehicle_number'] ?? null,
                'destination' => $validated['destination'] ?? null,
                'shipment_date' => Carbon::parse($validated['shipment_date']),
                'freight_payment_type' => $validated['freight_payment_type'],
                'freight_amount' => $freightAmount,
                'status' => $newStatus,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($request->boolean('sync_invoices')) {
                $selectedIds = $resolvedInvoices->pluck('id')->all();
                Invoice::where('tenant_id', $tenantId)
                    ->where('commercial_shipment_id', $shipment->id)
                    ->when(! empty($selectedIds), fn ($q) => $q->whereNotIn('id', $selectedIds))
                    ->update(['commercial_shipment_id' => null]);

                if (! empty($selectedIds)) {
                    Invoice::where('tenant_id', $tenantId)
                        ->whereIn('id', $selectedIds)
                        ->update(['commercial_shipment_id' => $shipment->id]);
                }
            }

            if ($request->hasFile('lr_document')) {
                $this->attachOrReplaceShipmentLr(
                    $shipment,
                    $request->file('lr_document'),
                    $validated['notes'] ?? null
                );
            }

            if ($wasScheduled && $isNowDispatched && $shipment->salesOrder) {
                FollowupTask::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $shipment->salesOrder->customer_id,
                    'type' => 'DELIVERY_CONFIRMATION',
                    'reason' => "Material dispatched under LR {$shipment->lr_number} ({$shipment->transporter}) for PO {$shipment->salesOrder->order_number}",
                    'priority' => 'HIGH',
                    'due_date' => Carbon::now()->addDays(3),
                    'status' => 'PENDING',
                    'pending_item' => "Delivery confirmation at {$shipment->destination}",
                    'next_action' => "Follow up with {$shipment->transporter} and confirm arrival with client",
                ]);

                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $shipment->salesOrder->customer_id,
                    'activity_type' => 'SHIPMENT',
                    'title' => "Consignment Dispatched (LR: {$shipment->lr_number})",
                    'description' => "Dispatched planned consignment {$shipment->shipment_number} under LR {$shipment->lr_number} via {$shipment->transporter} against PO {$shipment->salesOrder->order_number}.",
                ]);
            }

            DB::commit();

            if ($wasScheduled !== $isNowDispatched || strtoupper((string) $newStatus) === 'CANCELLED') {
                $this->triggerReorderEvaluation($tenantId);
            }

            $msg = ($wasScheduled && $isNowDispatched)
                ? "🚀 Consignment {$shipment->shipment_number} has been officially DISPATCHED with LR #{$shipment->lr_number}!"
                : "✓ Shipment {$shipment->shipment_number} updated successfully!";

            return redirect()->route('shipments.index')->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update shipment #{$shipment->public_id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['lr_document']),
            ]);

            return back()->withInput()->with('error', 'Failed to update shipment: '.$e->getMessage());
        }
    }

    public function destroy(CommercialShipment $shipment)
    {
        Gate::authorize('delete', $shipment);

        $tenantId = TenantManager::getTenantId();
        $shipment->loadMissing(['items.salesOrderItem.salesOrder']);

        DB::beginTransaction();
        try {
            $lrNo = $shipment->lr_number ?: $shipment->shipment_number;
            $affectedOrders = [];

            // 1. RESTORE PO BALANCES
            foreach ($shipment->items as $sItem) {
                $orderItem = $sItem->salesOrderItem;
                if ($orderItem) {
                    $restoredQty = (float) $sItem->quantity;
                    $newBalance = (float) $orderItem->balance_qty + $restoredQty;
                    $newShipped = max(0, (float) $orderItem->shipped_qty - $restoredQty);
                    $newStatus = $newShipped <= 0 ? 'PENDING' : 'PARTIAL';

                    $orderItem->update([
                        'balance_qty' => $newBalance,
                        'shipped_qty' => $newShipped,
                        'status' => $newStatus,
                    ]);

                    $order = $orderItem->salesOrder;
                    if ($order) {
                        $affectedOrders[$order->id] = $order;
                    }
                }
            }

            // 2. Re-evaluate Sales Orders status
            foreach ($affectedOrders as $ord) {
                $remainingBal = (float) $ord->items()->sum('balance_qty');
                $totalShipped = (float) $ord->items()->sum('shipped_qty');
                $ordStatus = $totalShipped <= 0 ? 'CONFIRMED' : ($remainingBal <= 0 ? 'COMPLETED' : 'PARTIALLY_DISPATCHED');

                $ord->update([
                    'status' => $ordStatus,
                ]);

                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $ord->customer_id,
                    'activity_type' => 'SHIPMENT',
                    'title' => "Shipment Deleted & Balance Restored (LR: {$lrNo})",
                    'description' => "Cancelled consignment {$lrNo}. Restored dispatched quantities back to PO {$ord->order_number}.",
                ]);
            }

            // 3. Delete shipment items and shipment
            $shipment->items()->delete();
            $shipment->delete();

            DB::commit();

            $this->triggerReorderEvaluation($tenantId);

            return redirect()->route('shipments.index')->with('success', "✓ Shipment {$lrNo} has been deleted and all PO balances have been restored!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete shipment #{$shipment->public_id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete shipment: '.$e->getMessage());
        }
    }

    public function updateStatus(Request $request, CommercialShipment $shipment)
    {
        Gate::authorize('update', $shipment);

        $shipment->loadMissing('salesOrder');
        $status = strtoupper(trim((string) $request->input('status', 'DELIVERED')));

        $actualDeliveryDate = $shipment->actual_delivery_date;
        if ($status === 'DELIVERED') {
            $actualDeliveryDate = Carbon::now();
            if ($request->filled('actual_delivery_date')) {
                try {
                    $rawDate = trim((string) $request->input('actual_delivery_date'));
                    if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $rawDate)) {
                        $actualDeliveryDate = Carbon::createFromFormat('d/m/Y', $rawDate);
                    } else {
                        $actualDeliveryDate = Carbon::parse($rawDate);
                    }
                } catch (\Throwable $e) {
                    $actualDeliveryDate = Carbon::now();
                }
            }
        }

        DB::beginTransaction();
        try {
            $shipment->update([
                'status' => $status,
                'actual_delivery_date' => $actualDeliveryDate,
            ]);

            if ($status === 'DELIVERED' && $shipment->salesOrder?->customer_id) {
                $lookupRef = $shipment->lr_number ?: $shipment->shipment_number;
                FollowupTask::where('customer_id', $shipment->salesOrder->customer_id)
                    ->where('status', 'PENDING')
                    ->where(function ($q) use ($lookupRef) {
                        $q->where('type', 'DELIVERY_CONFIRMATION')
                            ->where(function ($sq) use ($lookupRef) {
                                $sq->where('pending_item', 'like', "%{$lookupRef}%")
                                    ->orWhere('reason', 'like', "%{$lookupRef}%");
                            });
                    })
                    ->update([
                        'status' => 'COMPLETED',
                        'completed_at' => Carbon::now(),
                        'outcome_notes' => "Consignment LR {$lookupRef} marked delivered.",
                    ]);
            }

            DB::commit();

            if ($status === 'CANCELLED') {
                $this->triggerReorderEvaluation($shipment->tenant_id ?: TenantManager::getTenantId());
            }

            $label = $shipment->lr_number ?: $shipment->shipment_number;
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "✓ Shipment {$label} marked as {$status}!",
                    'status' => $status,
                ]);
            }

            return back()->with('success', "✓ Shipment {$label} marked as {$status}!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update status on shipment #{$shipment->public_id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update status: '.$e->getMessage(),
                ], 500);
            }

            return back()->with('error', 'Failed to update shipment status: '.$e->getMessage());
        }
    }

    /**
     * Attach initial LR BusinessDocument or add a new DocumentVersion on the existing LR BusinessDocument.
     */
    protected function attachOrReplaceShipmentLr(CommercialShipment $shipment, UploadedFile $file, ?string $notes = null): BusinessDocument
    {
        $tenantId = $shipment->tenant_id ?: TenantManager::getTenantId();
        $shipment->loadMissing(['lrDocument.versions', 'salesOrder', 'items.salesOrderItem.salesOrder']);

        $existingDoc = $shipment->lrDocument ?: BusinessDocument::where('tenant_id', $tenantId)
            ->where('commercial_shipment_id', $shipment->id)
            ->where('document_type', 'LR')
            ->orderByDesc('id')
            ->first();

        if ($existingDoc) {
            $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'lr_document');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
            $lrNumber = strtoupper(trim((string) ($shipment->lr_number ?: $shipment->shipment_number)));
            $nextVersion = ((int) $existingDoc->current_version) + 1;
            $safeLrNum = Str::slug($lrNumber, '_');
            $storageFilename = "doc_{$tenantId}_LR_{$safeLrNum}_v{$nextVersion}_".time().'.'.$ext;

            $disk = appStorageDisk();
            $storedPath = $file->storeAs("documents/{$tenantId}", $storageFilename, $disk);

            try {
                $existingDoc->versions()->update(['is_active' => false]);

                DocumentVersion::create([
                    'tenant_id' => $tenantId,
                    'document_id' => $existingDoc->id,
                    'version_number' => $nextVersion,
                    'file_path' => $storedPath,
                    'file_name' => $originalName,
                    'file_size' => $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                    'uploaded_by_user_id' => auth()->id(),
                    'change_note' => $notes ?: "Replaced LR document for Shipment {$shipment->shipment_number} (v{$nextVersion})",
                    'is_active' => true,
                ]);

                $existingDoc->update([
                    'document_number' => $lrNumber,
                    'document_date' => $shipment->shipment_date ?: $existingDoc->document_date,
                    'total_amount' => (float) ($shipment->freight_amount ?: 0),
                    'delivery_location' => $shipment->destination ?: $existingDoc->delivery_location,
                    'current_version' => $nextVersion,
                    'notes' => $notes ?: $existingDoc->notes,
                ]);

                $shipment->update(['proof_document_url' => $storedPath]);

                return $existingDoc;
            } catch (\Throwable $e) {
                Storage::disk($disk)->delete($storedPath);
                throw $e;
            }
        }

        if (! empty($shipment->lr_number)) {
            return $this->documentService->attachShipmentLr($shipment, $file, $notes);
        }

        // Fallback when scheduled shipment uploads an LR file before LR number is assigned
        $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'lr_document');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $docNum = strtoupper(trim((string) $shipment->shipment_number));
        $safeNum = Str::slug($docNum, '_');
        $storageFilename = "doc_{$tenantId}_LR_{$safeNum}_".time().'.'.$ext;
        $disk = appStorageDisk();
        $storedPath = $file->storeAs("documents/{$tenantId}", $storageFilename, $disk);

        $distinctOrders = $shipment->getDistinctOrders();
        $primaryOrder = $distinctOrders->first() ?: $shipment->salesOrder;

        try {
            $document = BusinessDocument::create([
                'tenant_id' => $tenantId,
                'document_type' => 'LR',
                'document_number' => $docNum,
                'document_date' => $shipment->shipment_date ?: Carbon::now(),
                'customer_id' => $primaryOrder?->customer_id,
                'sales_order_id' => $primaryOrder?->id,
                'commercial_shipment_id' => $shipment->id,
                'total_amount' => (float) ($shipment->freight_amount ?: 0),
                'currency' => 'INR',
                'delivery_location' => $shipment->destination,
                'status' => 'VERIFIED',
                'notes' => $notes ?: "Transport LR uploaded for Shipment {$shipment->shipment_number}",
                'extracted_metadata' => [
                    'source' => 'SHIPMENT_CREATION',
                    'shipment_number' => $shipment->shipment_number,
                    'original_file_name' => $originalName,
                ],
                'current_version' => 1,
                'created_by_user_id' => auth()->id(),
            ]);

            DocumentVersion::create([
                'tenant_id' => $tenantId,
                'document_id' => $document->id,
                'version_number' => 1,
                'file_path' => $storedPath,
                'file_name' => $originalName,
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'uploaded_by_user_id' => auth()->id(),
                'change_note' => "Initial LR upload for Shipment {$shipment->shipment_number}",
                'is_active' => true,
            ]);

            $shipment->update(['proof_document_url' => $storedPath]);

            return $document;
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($storedPath);
            throw $e;
        }
    }

    protected function detectStorageMimeType(string $disk, string $safePath): ?string
    {
        if (! class_exists(\finfo::class)) {
            return null;
        }

        try {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $driver = config("filesystems.disks.{$disk}.driver");
            if ($driver === 'local') {
                $fullPath = Storage::disk($disk)->path($safePath);
                if (is_file($fullPath)) {
                    $mime = $finfo->file($fullPath);

                    return is_string($mime) ? strtolower($mime) : null;
                }
            }

            $stream = Storage::disk($disk)->readStream($safePath);
            if ($stream !== false) {
                $sample = fread($stream, 4096);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if (is_string($sample) && $sample !== '') {
                    $mime = $finfo->buffer($sample);

                    return is_string($mime) ? strtolower($mime) : null;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    protected function resolveTransporterForRequest(Request $request, ?int $tenantId): ?Transporter
    {
        $raw = trim((string) $request->input('transporter_id', ''));
        if ($raw === '' || ! $tenantId) {
            return null;
        }

        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            $found = Transporter::where('tenant_id', $tenantId)->where('public_id', $raw)->first();
            if (! $found) {
                throw ValidationException::withMessages([
                    'transporter_id' => 'The selected transporter is invalid for this workspace.',
                ]);
            }

            return $found;
        }

        if (ctype_digit($raw)) {
            return Transporter::where('tenant_id', $tenantId)->find((int) $raw);
        }

        throw ValidationException::withMessages([
            'transporter_id' => 'The selected transporter is invalid.',
        ]);
    }

    protected function transporterIdValidationRules(Request $request, ?int $tenantId): array
    {
        $raw = trim((string) $request->input('transporter_id', ''));
        if ($raw !== '' && preg_match('/^[a-f0-9]{32}$/', $raw)) {
            return [
                'nullable',
                Rule::exists('transporters', 'public_id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ];
        }

        return [
            'nullable',
            Rule::exists('transporters', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
        ];
    }

    protected function resolveInvoicesForRequest(Request $request, ?int $tenantId)
    {
        $rawIds = $request->input('invoice_ids', []);
        if (! is_array($rawIds) || empty($rawIds) || ! $tenantId) {
            return collect();
        }

        $publicIds = [];
        $numericIds = [];
        foreach ($rawIds as $val) {
            $str = trim((string) $val);
            if ($str === '') {
                continue;
            }
            if (preg_match('/^[a-f0-9]{32}$/', $str)) {
                $publicIds[] = $str;
            } elseif (ctype_digit($str)) {
                $numericIds[] = (int) $str;
            } else {
                throw ValidationException::withMessages([
                    'invoice_ids' => 'One or more selected invoices are invalid.',
                ]);
            }
        }

        $resolved = collect();
        if (! empty($publicIds)) {
            $foundPub = Invoice::where('tenant_id', $tenantId)->whereIn('public_id', $publicIds)->get();
            if ($foundPub->count() !== count(array_unique($publicIds))) {
                throw ValidationException::withMessages([
                    'invoice_ids' => 'One or more selected invoices do not belong to your workspace.',
                ]);
            }
            $resolved = $resolved->merge($foundPub);
        }

        if (! empty($numericIds)) {
            $foundNum = Invoice::where('tenant_id', $tenantId)->whereIn('id', $numericIds)->get();
            if ($foundNum->count() !== count(array_unique($numericIds))) {
                throw ValidationException::withMessages([
                    'invoice_ids' => 'One or more selected invoices do not belong to your workspace.',
                ]);
            }
            $resolved = $resolved->merge($foundNum);
        }

        return $resolved->unique('id')->values();
    }

    protected function resolveCustomerFromInput(string $raw, ?int $tenantId): ?Customer
    {
        if (! $tenantId || $raw === '') {
            return null;
        }

        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            return Customer::where('tenant_id', $tenantId)->where('public_id', $raw)->first();
        }

        if (ctype_digit($raw)) {
            return Customer::where('tenant_id', $tenantId)->find((int) $raw);
        }

        return null;
    }

    protected function triggerReorderEvaluation(?int $tenantId): void
    {
        if (! $tenantId) {
            return;
        }

        try {
            $service = app(ReorderOpportunityService::class);
            if (method_exists($service, 'evaluateForTenant')) {
                $service->evaluateForTenant($tenantId);
            } elseif ($tenant = Tenant::find($tenantId)) {
                $service->evaluateTenant($tenant);
            }
        } catch (\Throwable $e) {
            Log::warning('Non-blocking reorder evaluation failed after shipment change: '.$e->getMessage());
        }
    }
}
