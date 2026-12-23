<?php

namespace App\Http\Controllers;

use App\Models\CommercialShipment;
use App\Models\Customer;
use App\Models\Transporter;
use App\Models\TransporterPayment;
use App\Scopes\TenantScope;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TransporterController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Transporter::class);

        $tenant = TenantManager::getTenant();
        $search = trim((string) $request->input('search', $request->input('q', '')));
        $cityFilter = trim((string) $request->input('city', ''));
        $stateFilter = trim((string) $request->input('state', ''));
        $statusFilter = strtoupper(trim((string) $request->input('status', 'ALL')));

        $query = Transporter::query()
            ->withCount('shipments')
            ->withSum([
                'shipments as total_freight_charged' => fn ($q) => $q
                    ->where('freight_amount', '>', 0)
                    ->where('status', '!=', 'CANCELLED'),
            ], 'freight_amount')
            ->withSum('payments as total_payments_amount', 'amount');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('transporter_name', 'like', "%{$search}%")
                    ->orWhere('transporter_code', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('state', 'like', "%{$search}%")
                    ->orWhere('transporter_id_gst', 'like', "%{$search}%")
                    ->orWhere('pan_number', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%")
                    ->orWhere('operating_areas', 'like', "%{$search}%")
                    ->orWhere('vehicle_types', 'like', "%{$search}%");
            });
        }

        if ($cityFilter !== '' && strtoupper($cityFilter) !== 'ALL') {
            $query->where('city', $cityFilter);
        }

        if ($stateFilter !== '' && strtoupper($stateFilter) !== 'ALL') {
            $query->where('state', $stateFilter);
        }

        if ($statusFilter === 'ACTIVE') {
            $query->where('is_active', true);
        } elseif ($statusFilter === 'INACTIVE') {
            $query->where('is_active', false);
        }

        $transporters = $query->orderBy('transporter_name')
            ->paginate(12)
            ->withQueryString();

        $cities = Transporter::whereNotNull('city')
            ->where('city', '!=', '')
            ->distinct()
            ->orderBy('city')
            ->pluck('city');

        $states = Transporter::whereNotNull('state')
            ->where('state', '!=', '')
            ->distinct()
            ->orderBy('state')
            ->pluck('state');

        $metrics = [
            'total' => Transporter::count(),
            'active' => Transporter::where('is_active', true)->count(),
            'total_shipments' => CommercialShipment::whereNotNull('transporter_id')->count(),
        ];

        return view('transporters.index', compact(
            'transporters',
            'tenant',
            'cities',
            'states',
            'metrics',
            'search',
            'cityFilter',
            'stateFilter',
            'statusFilter'
        ));
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Transporter::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'transporter_name' => 'required|string|max:150',
            'transporter_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('transporters', 'transporter_code')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'transporter_id_gst' => 'nullable|string|max:50',
            'pan_number' => 'nullable|string|max:30',
            'registration_number' => 'nullable|string|max:80',
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'branch_address' => 'nullable|string|max:1000',
            'operating_areas' => 'nullable|string|max:2000',
            'vehicle_types' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:120',
            'account_number' => 'nullable|string|max:50',
            'ifsc_code' => 'nullable|string|max:30',
            'opening_balance' => 'nullable|numeric',
            'is_active' => 'nullable|boolean',
        ]);

        $code = ! empty($validated['transporter_code'])
            ? strtoupper(trim($validated['transporter_code']))
            : $this->generateNextCode($tenantId);

        DB::beginTransaction();
        try {
            $transporter = Transporter::create([
                'tenant_id' => $tenantId,
                'transporter_code' => $code,
                'transporter_name' => trim($validated['transporter_name']),
                'transporter_id_gst' => ! empty($validated['transporter_id_gst']) ? strtoupper(trim($validated['transporter_id_gst'])) : null,
                'pan_number' => ! empty($validated['pan_number']) ? strtoupper(trim($validated['pan_number'])) : null,
                'registration_number' => $validated['registration_number'] ?? null,
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'branch_address' => $validated['branch_address'] ?? null,
                'operating_areas' => $validated['operating_areas'] ?? null,
                'vehicle_types' => $validated['vehicle_types'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'ifsc_code' => ! empty($validated['ifsc_code']) ? strtoupper(trim($validated['ifsc_code'])) : null,
                'opening_balance' => (float) ($validated['opening_balance'] ?? 0),
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            DB::commit();

            return redirect()->route('transporters.index')
                ->with('success', "✓ Transporter '{$transporter->transporter_name}' added successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create transporter: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to add transporter: '.$e->getMessage());
        }
    }

    public function show(Transporter $transporter)
    {
        Gate::authorize('view', $transporter);

        $request = request();
        $tenantId = TenantManager::getTenantId();

        $customerFilterRaw = trim((string) $request->input('customer_id', ''));
        $fromDate = trim((string) $request->input('from', ''));
        $toDate = trim((string) $request->input('to', ''));
        $statusFilter = strtoupper(trim((string) $request->input('status', 'ALL')));

        $resolvedCustomer = null;
        if ($customerFilterRaw !== '' && strtoupper($customerFilterRaw) !== 'ALL') {
            if (preg_match('/^[a-f0-9]{32}$/', $customerFilterRaw)) {
                $resolvedCustomer = Customer::where('tenant_id', $tenantId)->where('public_id', $customerFilterRaw)->first();
            } elseif (ctype_digit($customerFilterRaw)) {
                $resolvedCustomer = Customer::where('tenant_id', $tenantId)->find((int) $customerFilterRaw);
            }
        }

        $shipmentsQuery = CommercialShipment::with([
            'salesOrder.customer',
            'items.salesOrderItem.salesOrder.customer',
            'items.salesOrderItem.product',
            'invoices',
            'lrDocument.activeVersion',
            'lrDocument.versions',
        ])->where('transporter_id', $transporter->id);

        if ($resolvedCustomer) {
            $custId = $resolvedCustomer->id;
            $shipmentsQuery->where(function ($q) use ($custId) {
                $q->whereHas('salesOrder', fn ($sq) => $sq->where('customer_id', $custId))
                    ->orWhereHas('items.salesOrderItem.salesOrder', fn ($sq) => $sq->where('customer_id', $custId));
            });
        }

        if ($fromDate !== '') {
            try {
                $shipmentsQuery->whereDate('shipment_date', '>=', Carbon::parse($fromDate)->toDateString());
            } catch (\Throwable $e) {
                $fromDate = '';
            }
        }

        if ($toDate !== '') {
            try {
                $shipmentsQuery->whereDate('shipment_date', '<=', Carbon::parse($toDate)->toDateString());
            } catch (\Throwable $e) {
                $toDate = '';
            }
        }

        if ($statusFilter !== '' && $statusFilter !== 'ALL') {
            $shipmentsQuery->where('status', $statusFilter);
        }

        $shipments = $shipmentsQuery->orderByDesc('shipment_date')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        $totalFreightCharged = (float) CommercialShipment::where('transporter_id', $transporter->id)
            ->where('freight_amount', '>', 0)
            ->where('status', '!=', 'CANCELLED')
            ->sum('freight_amount');

        $totalPayments = (float) TransporterPayment::where('transporter_id', $transporter->id)
            ->sum('amount');

        $currentBalance = round((float) ($transporter->opening_balance ?? 0) + $totalFreightCharged - $totalPayments, 2);
        $totalShipmentsCount = CommercialShipment::where('transporter_id', $transporter->id)->count();

        $customers = Customer::orderBy('company_name')->get(['id', 'public_id', 'company_name']);

        return view('transporters.show', compact(
            'transporter',
            'shipments',
            'customers',
            'resolvedCustomer',
            'fromDate',
            'toDate',
            'statusFilter',
            'totalFreightCharged',
            'totalPayments',
            'currentBalance',
            'totalShipmentsCount'
        ));
    }

    public function update(Request $request, Transporter $transporter)
    {
        Gate::authorize('update', $transporter);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'transporter_name' => 'required|string|max:150',
            'transporter_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('transporters', 'transporter_code')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId))
                    ->ignore($transporter->id),
            ],
            'transporter_id_gst' => 'nullable|string|max:50',
            'pan_number' => 'nullable|string|max:30',
            'registration_number' => 'nullable|string|max:80',
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'branch_address' => 'nullable|string|max:1000',
            'operating_areas' => 'nullable|string|max:2000',
            'vehicle_types' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:120',
            'account_number' => 'nullable|string|max:50',
            'ifsc_code' => 'nullable|string|max:30',
            'opening_balance' => 'nullable|numeric',
            'is_active' => 'nullable|boolean',
        ]);

        DB::beginTransaction();
        try {
            $updateData = [
                'transporter_name' => trim($validated['transporter_name']),
                'transporter_code' => ! empty($validated['transporter_code'])
                    ? strtoupper(trim($validated['transporter_code']))
                    : $transporter->transporter_code,
                'transporter_id_gst' => ! empty($validated['transporter_id_gst'])
                    ? strtoupper(trim($validated['transporter_id_gst']))
                    : null,
                'pan_number' => ! empty($validated['pan_number'])
                    ? strtoupper(trim($validated['pan_number']))
                    : null,
                'registration_number' => $validated['registration_number'] ?? null,
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'branch_address' => $validated['branch_address'] ?? null,
                'operating_areas' => $validated['operating_areas'] ?? null,
                'vehicle_types' => $validated['vehicle_types'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'ifsc_code' => ! empty($validated['ifsc_code'])
                    ? strtoupper(trim($validated['ifsc_code']))
                    : null,
            ];

            if ($request->exists('opening_balance') && $request->input('opening_balance') !== null && $request->input('opening_balance') !== '') {
                $updateData['opening_balance'] = (float) $validated['opening_balance'];
            }

            if ($request->has('is_active')) {
                $updateData['is_active'] = $request->boolean('is_active');
            }

            $transporter->update($updateData);
            DB::commit();

            return back()->with('success', "✓ Transporter '{$transporter->transporter_name}' updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update transporter #{$transporter->public_id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to update transporter: '.$e->getMessage());
        }
    }

    public function destroy(Transporter $transporter)
    {
        Gate::authorize('delete', $transporter);

        $name = $transporter->transporter_name;

        DB::beginTransaction();
        try {
            $transporter->delete();
            DB::commit();

            return redirect()->route('transporters.index')
                ->with('success', "✓ Transporter '{$name}' deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete transporter #{$transporter->public_id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete transporter: '.$e->getMessage());
        }
    }

    public function ledger(Request $request, Transporter $transporter)
    {
        Gate::authorize('viewLedger', $transporter);

        $ledger = $this->buildTransporterLedgerData($request, $transporter);

        $shipmentsForSelect = CommercialShipment::where('transporter_id', $transporter->id)
            ->where('status', '!=', 'CANCELLED')
            ->orderByDesc('shipment_date')
            ->get(['id', 'public_id', 'shipment_number', 'lr_number', 'shipment_date', 'freight_amount']);

        return view('transporters.ledger', [
            'transporter' => $transporter,
            'period' => $ledger['period'],
            'month' => $ledger['month'],
            'year' => $ledger['year'],
            'fromDate' => $ledger['from_input'],
            'toDate' => $ledger['to_input'],
            'openingBalance' => $ledger['opening_balance'],
            'totalFreight' => $ledger['total_freight'],
            'totalPaid' => $ledger['total_paid'],
            'closingBalance' => $ledger['closing_balance'],
            'entries' => $ledger['entries'],
            'shipmentsForSelect' => $shipmentsForSelect,
        ]);
    }

    public function exportLedger(Request $request, Transporter $transporter)
    {
        Gate::authorize('viewLedger', $transporter);

        $ledger = $this->buildTransporterLedgerData($request, $transporter);
        $safeCode = sanitizeDownloadFilename($transporter->transporter_code ?: $transporter->transporter_name, 'transporter');
        $filename = "transport_ledger_{$safeCode}_".date('Ymd').'.csv';

        return response()->streamDownload(function () use ($transporter, $ledger) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['Transporter Ledger Statement']);
            fputcsv($out, ['Transporter', $transporter->transporter_name, 'Code', $transporter->transporter_code ?: 'N/A']);
            fputcsv($out, ['Period', strtoupper($ledger['period']), 'Window', ($ledger['from_input'] ?: 'Start').' to '.($ledger['to_input'] ?: 'Present')]);
            fputcsv($out, ['Opening Balance', number_format($ledger['opening_balance'], 2, '.', ''), 'Closing Balance', number_format($ledger['closing_balance'], 2, '.', '')]);
            fputcsv($out, []);

            fputcsv($out, [
                'Date',
                'Entry Type',
                'Reference / LR',
                'Shipment No',
                'Mode',
                'Details / Notes',
                'Freight Payable (Debit)',
                'Payment / Adjustment (Credit)',
                'Running Balance',
            ]);

            fputcsv($out, [
                $ledger['from_input'] ?: '—',
                'OPENING_BALANCE',
                'Opening Balance Brought Forward',
                '—',
                '—',
                'Base Opening + Prior Freight - Prior Payments',
                '0.00',
                '0.00',
                number_format($ledger['opening_balance'], 2, '.', ''),
            ]);

            foreach ($ledger['entries'] as $row) {
                fputcsv($out, [
                    $row['date'],
                    $row['kind'],
                    $row['reference'],
                    $row['shipment_number'] ?: '—',
                    $row['mode'] ?: '—',
                    $row['notes'] ?: ($row['client_names'] ?: '—'),
                    number_format($row['debit'], 2, '.', ''),
                    number_format($row['credit'], 2, '.', ''),
                    number_format($row['running_balance'], 2, '.', ''),
                ]);
            }

            fputcsv($out, [
                $ledger['to_input'] ?: date('Y-m-d'),
                'CLOSING_BALANCE',
                'Closing Payable Balance',
                '—',
                '—',
                'Opening + Window Freight - Window Payments',
                number_format($ledger['total_freight'], 2, '.', ''),
                number_format($ledger['total_paid'], 2, '.', ''),
                number_format($ledger['closing_balance'], 2, '.', ''),
            ]);

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function storePayment(Request $request, Transporter $transporter)
    {
        Gate::authorize('recordPayment', $transporter);

        $tenantId = TenantManager::getTenantId();

        $rawShipmentId = trim((string) $request->input('commercial_shipment_id', ''));
        $resolvedShipment = null;
        if ($rawShipmentId !== '') {
            if (preg_match('/^[a-f0-9]{32}$/', $rawShipmentId)) {
                $resolvedShipment = CommercialShipment::where('tenant_id', $tenantId)
                    ->where('transporter_id', $transporter->id)
                    ->where('public_id', $rawShipmentId)
                    ->first();
                if (! $resolvedShipment) {
                    return back()->withInput()->withErrors([
                        'commercial_shipment_id' => 'Selected shipment does not belong to this transporter.',
                    ]);
                }
            }
        }

        $validated = $request->validate([
            'entry_type' => 'nullable|in:PAYMENT,ADJUSTMENT',
            'payment_date' => 'required|date',
            'amount' => 'required|numeric|min:0.01',
            'payment_mode' => 'nullable|string|max:40',
            'reference_number' => 'nullable|string|max:100',
            'commercial_shipment_id' => $resolvedShipment
                ? 'nullable'
                : [
                    'nullable',
                    Rule::exists('commercial_shipments', 'id')
                        ->where(fn ($q) => $q->where('tenant_id', $tenantId)->where('transporter_id', $transporter->id)),
                ],
            'notes' => 'nullable|string|max:1000',
        ]);

        DB::beginTransaction();
        try {
            $entryType = $validated['entry_type'] ?? TransporterPayment::TYPE_PAYMENT;
            $payment = TransporterPayment::create([
                'tenant_id' => $tenantId,
                'transporter_id' => $transporter->id,
                'commercial_shipment_id' => $resolvedShipment?->id ?? ($validated['commercial_shipment_id'] ?? null),
                'entry_type' => $entryType,
                'payment_date' => Carbon::parse($validated['payment_date'])->toDateString(),
                'amount' => (float) $validated['amount'],
                'payment_mode' => $validated['payment_mode'] ?? ($entryType === TransporterPayment::TYPE_ADJUSTMENT ? 'ADJUSTMENT' : 'NEFT'),
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by_user_id' => auth()->id(),
            ]);

            DB::commit();

            return redirect()->route('transporters.ledger', $transporter)
                ->with('success', '✓ '.($entryType === 'ADJUSTMENT' ? 'Adjustment' : 'Payment').' of '.formatINR($payment->amount).' recorded on ledger.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to record transporter payment for #{$transporter->public_id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to record payment: '.$e->getMessage());
        }
    }

    /**
     * Build chronological transport ledger data without double-counting freight or payments.
     *
     * @return array<string, mixed>
     */
    protected function buildTransporterLedgerData(Request $request, Transporter $transporter): array
    {
        $hasCustomDates = $request->filled('from') || $request->filled('to');
        $period = strtolower(trim((string) $request->input('period', $hasCustomDates ? 'custom' : 'monthly')));
        if (! in_array($period, ['monthly', 'yearly', 'custom'], true)) {
            $period = 'monthly';
        }

        $monthInput = trim((string) $request->input('month', now()->format('Y-m')));
        $yearInput = trim((string) $request->input('year', now()->format('Y')));
        $from = null;
        $to = null;

        if ($period === 'monthly') {
            try {
                $parsedMonth = Carbon::createFromFormat('Y-m', $monthInput);
            } catch (\Throwable $e) {
                $parsedMonth = now();
                $monthInput = $parsedMonth->format('Y-m');
            }
            $from = $parsedMonth->copy()->startOfMonth();
            $to = $parsedMonth->copy()->endOfMonth();
        } elseif ($period === 'yearly') {
            $yr = ctype_digit($yearInput) ? (int) $yearInput : (int) now()->format('Y');
            $yearInput = (string) $yr;
            $from = Carbon::create($yr, 1, 1)->startOfDay();
            $to = Carbon::create($yr, 12, 31)->endOfDay();
        } else {
            if ($request->filled('from')) {
                try {
                    $from = Carbon::parse($request->input('from'))->startOfDay();
                } catch (\Throwable $e) {
                    $from = null;
                }
            }
            if ($request->filled('to')) {
                try {
                    $to = Carbon::parse($request->input('to'))->endOfDay();
                } catch (\Throwable $e) {
                    $to = null;
                }
            }
        }

        $baseOpening = (float) ($transporter->opening_balance ?? 0);
        if ($from !== null) {
            $priorFreight = (float) CommercialShipment::where('transporter_id', $transporter->id)
                ->where('freight_amount', '>', 0)
                ->where('status', '!=', 'CANCELLED')
                ->where('shipment_date', '<', $from)
                ->sum('freight_amount');

            $priorPayments = (float) TransporterPayment::where('transporter_id', $transporter->id)
                ->whereDate('payment_date', '<', $from->toDateString())
                ->sum('amount');

            $openingBalance = round($baseOpening + $priorFreight - $priorPayments, 2);
        } else {
            $openingBalance = round($baseOpening, 2);
        }

        $shipmentsQuery = CommercialShipment::with([
            'salesOrder.customer',
            'items.salesOrderItem.salesOrder.customer',
            'lrDocument.activeVersion',
        ])
            ->where('transporter_id', $transporter->id)
            ->where('freight_amount', '>', 0)
            ->where('status', '!=', 'CANCELLED');

        if ($from !== null) {
            $shipmentsQuery->where('shipment_date', '>=', $from);
        }
        if ($to !== null) {
            $shipmentsQuery->where('shipment_date', '<=', $to);
        }

        $shipments = $shipmentsQuery->orderBy('shipment_date')->orderBy('id')->get();

        $paymentsQuery = TransporterPayment::with(['commercialShipment', 'createdByUser'])
            ->where('transporter_id', $transporter->id);

        if ($from !== null) {
            $paymentsQuery->whereDate('payment_date', '>=', $from->toDateString());
        }
        if ($to !== null) {
            $paymentsQuery->whereDate('payment_date', '<=', $to->toDateString());
        }

        $payments = $paymentsQuery->orderBy('payment_date')->orderBy('id')->get();

        $rawEntries = collect();

        foreach ($shipments as $s) {
            $dateStr = $s->shipment_date ? $s->shipment_date->format('Y-m-d') : '';
            $rawEntries->push([
                'date' => $dateStr,
                'sort_group' => 0,
                'sort_id' => $s->id,
                'kind' => 'FREIGHT',
                'label' => 'Freight Payable',
                'reference' => $s->lr_number ?: $s->shipment_number,
                'shipment_number' => $s->shipment_number,
                'shipment_public_id' => $s->public_id,
                'lr_url' => $s->lr_url,
                'client_names' => $s->customer_names,
                'mode' => $s->freight_payment_type,
                'notes' => trim(($s->destination ? "To {$s->destination}" : '').($s->notes ? " · {$s->notes}" : '')),
                'debit' => round((float) $s->freight_amount, 2),
                'credit' => 0.0,
            ]);
        }

        foreach ($payments as $p) {
            $dateStr = $p->payment_date ? $p->payment_date->format('Y-m-d') : '';
            $isAdj = $p->entry_type === TransporterPayment::TYPE_ADJUSTMENT;
            $rawEntries->push([
                'date' => $dateStr,
                'sort_group' => 1,
                'sort_id' => $p->id,
                'kind' => $p->entry_type ?: TransporterPayment::TYPE_PAYMENT,
                'label' => $isAdj ? 'Adjustment' : 'Payment',
                'reference' => $p->reference_number ?: ('PAY-'.strtoupper(substr($p->public_id, 0, 8))),
                'shipment_number' => $p->commercialShipment?->shipment_number,
                'shipment_public_id' => $p->commercialShipment?->public_id,
                'lr_url' => $p->commercialShipment?->lr_url,
                'client_names' => null,
                'mode' => $p->payment_mode ?: ($isAdj ? 'ADJUSTMENT' : 'PAYMENT'),
                'notes' => (string) ($p->notes ?? ''),
                'debit' => 0.0,
                'credit' => round((float) $p->amount, 2),
            ]);
        }

        $sorted = $rawEntries->sortBy([
            ['date', 'asc'],
            ['sort_group', 'asc'],
            ['sort_id', 'asc'],
        ])->values();

        $running = $openingBalance;
        $entries = $sorted->map(function (array $entry) use (&$running): array {
            $running = round($running + $entry['debit'] - $entry['credit'], 2);
            $entry['running_balance'] = $running;

            return $entry;
        });

        $totalFreight = round((float) $entries->sum('debit'), 2);
        $totalPaid = round((float) $entries->sum('credit'), 2);
        $closingBalance = round($openingBalance + $totalFreight - $totalPaid, 2);

        return [
            'period' => $period,
            'month' => $monthInput,
            'year' => $yearInput,
            'from_input' => $from ? $from->format('Y-m-d') : '',
            'to_input' => $to ? $to->format('Y-m-d') : '',
            'opening_balance' => $openingBalance,
            'total_freight' => $totalFreight,
            'total_paid' => $totalPaid,
            'closing_balance' => $closingBalance,
            'entries' => $entries,
        ];
    }

    protected function generateNextCode(?int $tenantId): string
    {
        if (! $tenantId) {
            return 'TRN-0001';
        }

        $codes = Transporter::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereNotNull('transporter_code')
            ->pluck('transporter_code');

        $max = 0;
        foreach ($codes as $code) {
            if (preg_match('/TRN[-_]?(\d+)/i', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        do {
            $max++;
            $candidate = 'TRN-'.str_pad((string) $max, 4, '0', STR_PAD_LEFT);
            $exists = Transporter::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->where('transporter_code', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }
}
