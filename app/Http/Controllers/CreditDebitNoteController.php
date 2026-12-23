<?php

namespace App\Http\Controllers;

use App\Models\CreditDebitNote;
use App\Models\CreditDebitNoteItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Services\TenantManager;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CreditDebitNoteController extends Controller
{
    use AuthorizesRequests;

    /**
     * Display a listing of Credit and Debit Notes with filters and KPIs
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', CreditDebitNote::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $search = trim((string) $request->query('q', ''));
        $type = $request->query('type', 'ALL');
        $status = $request->query('status', 'ALL');
        $customerFilter = trim((string) ($request->query('customer') ?? $request->query('customer_id') ?? ''));

        $query = CreditDebitNote::with(['customer', 'invoice', 'items'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('note_date')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('note_number', 'like', "%{$search}%")
                    ->orWhere('original_invoice_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('company_name', 'like', "%{$search}%")
                            ->orWhere('customer_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($type !== 'ALL') {
            $query->where('note_type', $type);
        }

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        $resolvedCustomerId = null;
        if ($customerFilter !== '') {
            $resolved = $this->resolveTenantRecordId(Customer::class, $customerFilter, $tenantId);
            if ($resolved !== null) {
                $resolvedCustomerId = (int) $resolved;
                $query->where('customer_id', $resolvedCustomerId);
            }
        }

        $notes = $query->paginate(15)->withQueryString();

        $allActiveNotes = CreditDebitNote::where('tenant_id', $tenantId)
            ->where('status', '!=', CreditDebitNote::STATUS_CANCELLED)
            ->get();

        $totalCreditAmount = $allActiveNotes
            ->whereIn('note_type', [CreditDebitNote::TYPE_CREDIT, 'CREDIT'])
            ->sum('total_amount');

        $totalDebitAmount = $allActiveNotes
            ->whereIn('note_type', [CreditDebitNote::TYPE_DEBIT, 'DEBIT'])
            ->sum('total_amount');

        $netAdjustment = $totalDebitAmount - $totalCreditAmount;

        $customers = Customer::where('tenant_id', $tenantId)
            ->orderBy('company_name')
            ->get(['id', 'public_id', 'company_name', 'customer_code', 'gst_number', 'state']);

        $invoices = Invoice::where('tenant_id', $tenantId)
            ->with(['customer', 'items', 'creditDebitNotes'])
            ->orderByDesc('invoice_date')
            ->limit(100)
            ->get();

        $year = date('Y');
        $lastCredit = CreditDebitNote::where('tenant_id', $tenantId)
            ->whereIn('note_type', [CreditDebitNote::TYPE_CREDIT, 'CREDIT'])
            ->whereYear('created_at', $year)
            ->count();
        $nextCreditNumber = sprintf('CN-%s-%04d', $year, $lastCredit + 1);

        $lastDebit = CreditDebitNote::where('tenant_id', $tenantId)
            ->whereIn('note_type', [CreditDebitNote::TYPE_DEBIT, 'DEBIT'])
            ->whereYear('created_at', $year)
            ->count();
        $nextDebitNumber = sprintf('DN-%s-%04d', $year, $lastDebit + 1);

        return view('credit_debit_notes.index', [
            'notes' => $notes,
            'search' => $search,
            'type' => $type,
            'status' => $status,
            'customerId' => $customerFilter,
            'resolvedCustomerId' => $resolvedCustomerId,
            'totalCreditAmount' => $totalCreditAmount,
            'totalDebitAmount' => $totalDebitAmount,
            'netAdjustment' => $netAdjustment,
            'customers' => $customers,
            'invoices' => $invoices,
            'nextCreditNumber' => $nextCreditNumber,
            'nextDebitNumber' => $nextDebitNumber,
        ]);
    }

    /**
     * API endpoint to retrieve invoice details and line items for prefilling
     */
    public function apiGetInvoice(Invoice $invoice)
    {
        $this->authorize('viewAny', CreditDebitNote::class);
        $this->authorize('view', $invoice);

        $invoice->load(['customer', 'items.product']);

        $invoiceGstRate = (float) $invoice->subtotal > 0
            ? round(((float) $invoice->gst_amount / (float) $invoice->subtotal) * 100, 2)
            : 5.00;

        $items = $invoice->items->map(function ($it) use ($invoiceGstRate) {
            $taxRate = ($it->product && $it->product->tax_rate_percent !== null)
                ? (float) $it->product->tax_rate_percent
                : $invoiceGstRate;

            return [
                'id' => $it->id,
                'product_public_id' => $it->product?->public_id,
                'description' => $it->product?->product_name ?? 'Line Item',
                'hsn_code' => $it->product?->hsn_code ?? '07129020',
                'quantity' => (float) $it->quantity,
                'uom' => $it->product?->uom ?? 'KGS',
                'rate' => (float) $it->rate,
                'amount' => (float) $it->amount,
                'tax_rate_percent' => $taxRate,
            ];
        });

        return response()->json([
            'success' => true,
            'invoice' => [
                'public_id' => $invoice->public_id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '',
                'total_amount' => (float) $invoice->total_amount,
                'balance_due' => (float) $invoice->balance_due,
                'adjusted_total_amount' => (float) $invoice->adjusted_total_amount,
                'adjusted_balance_due' => (float) $invoice->adjusted_balance_due,
                'total_credited_amount' => (float) $invoice->total_credited_amount,
                'total_debited_amount' => (float) $invoice->total_debited_amount,
                'customer_public_id' => $invoice->customer?->public_id,
                'customer_name' => $invoice->customer?->company_name ?? 'Unknown',
                'customer_gst' => $invoice->customer?->gst_number ?? '',
                'customer_state' => $invoice->customer?->state ?? '',
            ],
            'items' => $items,
        ]);
    }

    /**
     * Store a newly created Credit or Debit Note with items
     */
    public function store(Request $request)
    {
        $this->authorize('create', CreditDebitNote::class);

        $tenantId = TenantManager::getTenantId();
        $tenant = TenantManager::getTenant();
        if (! $tenantId || ! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $this->normalizeNoteInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'note_type' => 'required|in:CREDIT_NOTE,DEBIT_NOTE,CREDIT,DEBIT',
            'note_number' => ['required', 'string', 'max:50', Rule::unique('credit_debit_notes', 'note_number')->where('tenant_id', $tenantId)],
            'note_date' => 'required|date',
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'invoice_id' => ['nullable', Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'original_invoice_number' => 'nullable|string|max:50',
            'reason' => 'required|string|max:150',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:255',
            'items.*.hsn_code' => 'nullable|string|max:30',
            'items.*.quantity' => 'required|numeric|min:0',
            'items.*.uom' => 'nullable|string|max:20',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.tax_rate_percent' => 'nullable|numeric|min:0|max:100',
            'items.*.product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.invoice_item_id' => ['nullable', Rule::exists('invoice_items', 'id')->where('tenant_id', $tenantId)],
        ]);

        $customer = Customer::where('tenant_id', $tenantId)->findOrFail($validated['customer_id']);
        $invoiceId = $validated['invoice_id'] ?? null;
        $originalInvNumber = $validated['original_invoice_number'] ?? null;

        $isInterstate = false;
        if (! empty($customer->gst_number) && ! empty($tenant?->tax_id_number)) {
            $custCode = substr(trim($customer->gst_number), 0, 2);
            $tenantCode = substr(trim($tenant->tax_id_number), 0, 2);
            $isInterstate = ($custCode !== $tenantCode);
        } elseif (! empty($customer->state) && ! empty($tenant?->state)) {
            $isInterstate = (strcasecmp(trim($customer->state), trim($tenant->state)) !== 0);
        }

        DB::beginTransaction();
        try {
            $invoiceLocked = null;
            if (! empty($invoiceId)) {
                $invoiceLocked = Invoice::where('id', $invoiceId)
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $originalInvNumber = $originalInvNumber ?: $invoiceLocked->invoice_number;
            }

            $custLocked = Customer::where('id', $customer->id)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $subtotal = 0.00;
            $taxAmount = 0.00;
            $preparedItems = [];

            foreach ($validated['items'] as $item) {
                $qty = (float) ($item['quantity'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $itemSubtotal = round($qty * $rate, 2);

                $taxRate = array_key_exists('tax_rate_percent', $item) && $item['tax_rate_percent'] !== null && $item['tax_rate_percent'] !== ''
                    ? (float) $item['tax_rate_percent']
                    : 5.00;
                $itemTax = round($itemSubtotal * ($taxRate / 100), 2);
                $itemTotal = round($itemSubtotal + $itemTax, 2);

                $subtotal += $itemSubtotal;
                $taxAmount += $itemTax;

                $preparedItems[] = [
                    'tenant_id' => $tenantId,
                    'invoice_item_id' => $item['invoice_item_id'] ?? null,
                    'product_id' => $item['product_id'] ?? null,
                    'description' => $item['description'],
                    'hsn_code' => $item['hsn_code'] ?? '07129020',
                    'quantity' => $qty,
                    'uom' => $item['uom'] ?? 'KGS',
                    'rate' => $rate,
                    'subtotal' => $itemSubtotal,
                    'tax_rate_percent' => $taxRate,
                    'tax_amount' => $itemTax,
                    'total_amount' => $itemTotal,
                ];
            }

            $totalAmount = round($subtotal + $taxAmount, 2);

            $isCredit = in_array($validated['note_type'], [CreditDebitNote::TYPE_CREDIT, 'CREDIT'], true);
            if ($isCredit && $invoiceLocked) {
                $maxAllowableCredit = (float) $invoiceLocked->adjusted_balance_due;
                if ($maxAllowableCredit <= 0.00) {
                    DB::rollBack();
                    $msg = "🚫 Disallowed: Invoice {$invoiceLocked->invoice_number} is already fully settled. Credit notes cannot be issued against fully settled invoices without customer credit/refund allocation tracking.";
                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json(['success' => false, 'message' => $msg], 422);
                    }

                    return back()->withInput()->with('error', $msg);
                }

                if ($totalAmount > round($maxAllowableCredit, 2)) {
                    DB::rollBack();
                    $msg = '🚫 Disallowed: Credit note total ('.formatINR($totalAmount).') exceeds invoice remaining unpaid balance ('.formatINR($maxAllowableCredit).") on {$invoiceLocked->invoice_number}.";
                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json(['success' => false, 'message' => $msg], 422);
                    }

                    return back()->withInput()->with('error', $msg);
                }
            }

            if ($isInterstate) {
                $igstAmount = $taxAmount;
                $cgstAmount = 0.00;
                $sgstAmount = 0.00;
            } else {
                $cgstAmount = round($taxAmount / 2, 2);
                $sgstAmount = round($taxAmount - $cgstAmount, 2);
                $igstAmount = 0.00;
            }

            $note = CreditDebitNote::create([
                'tenant_id' => $tenantId,
                'customer_id' => $customer->id,
                'invoice_id' => $invoiceLocked?->id,
                'note_type' => $validated['note_type'],
                'note_number' => strtoupper(trim($validated['note_number'])),
                'note_date' => $validated['note_date'],
                'original_invoice_number' => $originalInvNumber,
                'reason' => $validated['reason'],
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'cgst_amount' => $cgstAmount,
                'sgst_amount' => $sgstAmount,
                'igst_amount' => $igstAmount,
                'is_interstate' => $isInterstate,
                'total_amount' => $totalAmount,
                'status' => CreditDebitNote::STATUS_ISSUED,
                'created_by_user_id' => auth()->id(),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($preparedItems as $pItem) {
                $pItem['credit_debit_note_id'] = $note->id;
                CreditDebitNoteItem::create($pItem);
            }

            $custLocked->recalculateOutstandingAmount();

            DB::commit();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "{$note->type_label} {$note->note_number} generated successfully.",
                    'note_public_id' => $note->public_id,
                    'redirect_url' => route('credit-debit-notes.show', $note),
                ]);
            }

            return redirect()->route('credit-debit-notes.show', $note)
                ->with('success', "✓ {$note->type_label} '{$note->note_number}' created successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create Credit/Debit Note: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create note: '.$e->getMessage(),
                ], 500);
            }

            return back()->withInput()->with('error', 'Failed to create note: '.$e->getMessage());
        }
    }

    /**
     * Display note details
     */
    public function show(CreditDebitNote $creditDebitNote)
    {
        $this->authorize('view', $creditDebitNote);

        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $note = $creditDebitNote->load(['customer', 'invoice', 'items.product', 'createdByUser']);

        return view('credit_debit_notes.show', compact('note', 'tenant'));
    }

    /**
     * Printable Voucher View
     */
    public function print(CreditDebitNote $creditDebitNote)
    {
        $this->authorize('view', $creditDebitNote);

        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $note = $creditDebitNote->load(['customer', 'invoice', 'items.product', 'createdByUser']);

        return view('credit_debit_notes.print', compact('note', 'tenant'));
    }

    /**
     * Cancel an issued Credit or Debit Note safely
     */
    public function cancel(CreditDebitNote $creditDebitNote)
    {
        $this->authorize('cancel', $creditDebitNote);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        DB::beginTransaction();
        try {
            $note = CreditDebitNote::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($creditDebitNote->id);

            if ($note->status === CreditDebitNote::STATUS_CANCELLED) {
                DB::rollBack();

                return back()->with('info', "Note '{$note->note_number}' is already cancelled.");
            }

            $inv = null;
            if ($note->invoice_id) {
                $inv = Invoice::where('tenant_id', $tenantId)->where('id', $note->invoice_id)->lockForUpdate()->first();
            }

            if ($note->is_debit_note && $inv) {
                $hypotheticalTotal = (float) $inv->total_amount + ((float) $inv->total_debited_amount - (float) $note->total_amount) - (float) $inv->total_credited_amount;
                if ((float) $inv->amount_received > round($hypotheticalTotal, 2)) {
                    DB::rollBack();

                    return back()->with('error', "🚫 Disallowed: Cannot cancel Debit Note '{$note->note_number}' because recorded payments (".formatINR($inv->amount_received).') exceed the resulting invoice total ('.formatINR($hypotheticalTotal).').');
                }
            }

            $note->update([
                'status' => CreditDebitNote::STATUS_CANCELLED,
                'notes' => ($note->notes ? $note->notes."\n" : '').'Cancelled on '.date('Y-m-d H:i').' by user #'.auth()->id(),
            ]);

            if ($note->customer_id) {
                $cust = Customer::where('tenant_id', $tenantId)->where('id', $note->customer_id)->lockForUpdate()->first();
                if ($cust) {
                    $cust->recalculateOutstandingAmount();
                }
            }

            DB::commit();

            return back()->with('success', "✓ {$note->type_label} '{$note->note_number}' has been cancelled.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to cancel note #{$creditDebitNote->id}: ".$e->getMessage());

            return back()->with('error', 'Failed to cancel note: '.$e->getMessage());
        }
    }

    private function normalizeNoteInputIdentifiers(Request $request, int $tenantId): void
    {
        $updates = [];

        if ($request->has('customer_id')) {
            $updates['customer_id'] = $this->resolveTenantRecordId(Customer::class, $request->input('customer_id'), $tenantId);
        }
        if ($request->has('invoice_id')) {
            $updates['invoice_id'] = $this->resolveTenantRecordId(Invoice::class, $request->input('invoice_id'), $tenantId);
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
}
