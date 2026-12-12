<?php

namespace App\Http\Controllers;

use App\Models\CreditDebitNote;
use App\Models\CreditDebitNoteItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\DashboardAnalyticsService;
use App\Services\TenantManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CreditDebitNoteController extends Controller
{
    /**
     * Display a listing of Credit and Debit Notes with filters and KPIs
     */
    public function index(Request $request)
    {
        $tenantId = $this->requireTenantContext();
        $search = $request->query('q', '');
        $type = $request->query('type', 'ALL');
        $status = $request->query('status', 'ALL');
        $customerId = $request->query('customer_id');

        $query = CreditDebitNote::with(['customer', 'invoice', 'items'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('note_date')
            ->orderByDesc('id');

        if (! empty($search)) {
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

        if (! empty($customerId)) {
            $query->where('customer_id', (int) $customerId);
        }

        $notes = $query->paginate(25)->withQueryString();

        // Calculate KPI summaries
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
            ->get(['id', 'company_name', 'customer_code', 'gst_number', 'state']);

        $invoices = Invoice::where('tenant_id', $tenantId)
            ->with(['customer', 'items', 'creditDebitNotes'])
            ->orderByDesc('invoice_date')
            ->limit(100)
            ->get();

        // Auto-suggest next sequential numbers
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

        return view('credit_debit_notes.index', compact(
            'notes',
            'search',
            'type',
            'status',
            'customerId',
            'totalCreditAmount',
            'totalDebitAmount',
            'netAdjustment',
            'customers',
            'invoices',
            'nextCreditNumber',
            'nextDebitNumber'
        ));
    }

    /**
     * API endpoint to retrieve invoice details and line items for prefilling
     */
    public function apiGetInvoice($invoiceId)
    {
        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }
        $invoice = Invoice::with(['customer', 'items.product'])
            ->where('tenant_id', $tenantId)
            ->findOrFail($invoiceId);

        $items = $invoice->items->map(function ($it) {
            return [
                'id' => $it->id,
                'product_id' => $it->product_id,
                'description' => $it->product?->product_name ?? 'Line Item',
                'hsn_code' => $it->product?->hsn_code ?? '07129020',
                'quantity' => (float) $it->quantity,
                'uom' => $it->product?->uom ?? 'KGS',
                'rate' => (float) $it->rate,
                'amount' => (float) $it->amount,
                'tax_rate_percent' => (float) ($it->product?->tax_rate_percent ?? 5.00),
            ];
        });

        return response()->json([
            'success' => true,
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '',
                'total_amount' => (float) $invoice->total_amount,
                'balance_due' => (float) $invoice->balance_due,
                'adjusted_total_amount' => (float) $invoice->adjusted_total_amount,
                'adjusted_balance_due' => (float) $invoice->adjusted_balance_due,
                'total_credited_amount' => (float) $invoice->total_credited_amount,
                'total_debited_amount' => (float) $invoice->total_debited_amount,
                'customer_id' => $invoice->customer_id,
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
        $tenantId = $this->authorizePermissionAction('manage-invoices', 'Unauthorized: You do not have permission to issue credit or debit notes.');
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        if ($request->filled('note_number')) {
            $request->merge(['note_number' => strtoupper(trim((string) $request->input('note_number')))]);
        }

        $validated = $request->validate([
            'note_type' => 'required|in:CREDIT_NOTE,DEBIT_NOTE,CREDIT,DEBIT',
            'note_number' => ['required', 'string', 'max:50', $this->tenantUnique('credit_debit_notes', 'note_number', null, $tenantId)],
            'note_date' => 'required|date',
            'customer_id' => ['required', $this->tenantExists('customers', 'id', $tenantId)],
            'invoice_id' => ['nullable', $this->tenantExists('invoices', 'id', $tenantId)],
            'original_invoice_number' => 'nullable|string|max:50',
            'reason' => 'required|string|max:150',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:255',
            'items.*.hsn_code' => 'nullable|string|max:30',
            'items.*.quantity' => 'required|numeric|min:0',
            'items.*.uom' => 'nullable|string|max:20',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.tax_rate_percent' => 'nullable|numeric|min:0',
            'items.*.product_id' => ['nullable', $this->tenantExists('products', 'id', $tenantId)],
            'items.*.invoice_item_id' => ['nullable', $this->tenantExists('invoice_items', 'id', $tenantId)],
        ]);

        $customer = Customer::where('tenant_id', $tenantId)->findOrFail($validated['customer_id']);
        $invoiceId = $validated['invoice_id'] ?? null;
        $originalInvNumber = $validated['original_invoice_number'] ?? null;

        if (! empty($invoiceId)) {
            $linkedInvoice = Invoice::where('tenant_id', $tenantId)->findOrFail($invoiceId);
            if ((int) $linkedInvoice->customer_id !== (int) $customer->id) {
                throw ValidationException::withMessages([
                    'invoice_id' => ['The selected invoice does not belong to the chosen customer.'],
                ]);
            }

            foreach ($validated['items'] as $idx => $itemInput) {
                if (! empty($itemInput['invoice_item_id'])) {
                    $belongsToInvoice = InvoiceItem::where('tenant_id', $tenantId)
                        ->where('invoice_id', $linkedInvoice->id)
                        ->where('id', $itemInput['invoice_item_id'])
                        ->exists();

                    if (! $belongsToInvoice) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.invoice_item_id" => ['The selected invoice line item does not belong to the chosen invoice.'],
                        ]);
                    }
                }
            }
        }

        // Check if interstate trade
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
            // Strict consistent lock hierarchy: INVOICE first, CUSTOMER second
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

            // Compute Subtotal and Taxes
            $subtotal = 0.00;
            $taxAmount = 0.00;
            $preparedItems = [];

            foreach ($validated['items'] as $item) {
                $qty = (float) ($item['quantity'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $itemSubtotal = round($qty * $rate, 2);

                $taxRate = isset($item['tax_rate_percent']) ? (float) $item['tax_rate_percent'] : 5.00;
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

            $isCredit = in_array($validated['note_type'], [CreditDebitNote::TYPE_CREDIT, 'CREDIT']);
            if ($isCredit && $invoiceLocked) {
                // RULE D-1: Credit note cannot exceed unpaid adjusted balance due on the invoice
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

            // Interstate tax breakdown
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

            // Always reconcile customer outstanding under lock
            $custLocked->recalculateOutstandingAmount();

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "{$note->type_label} {$note->note_number} generated successfully.",
                    'note' => $note,
                ]);
            }

            return redirect()->route('credit-debit-notes.show', $note->id)
                ->with('success', "✓ {$note->type_label} '{$note->note_number}' created successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create Credit/Debit Note: '.$e->getMessage(), $this->safeRequestLogContext($request));

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $this->safeExceptionMessage($e, 'Failed to create note'),
                ], 500);
            }

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to create note'));
        }
    }

    /**
     * Display note details
     */
    public function show($id)
    {
        $tenantId = TenantManager::getTenantId();
        $tenant = TenantManager::getTenant();
        if (! $tenantId || ! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $note = CreditDebitNote::with(['customer', 'invoice', 'items.product', 'createdByUser'])
            ->where('tenant_id', $tenantId)
            ->findOrFail($id);

        return view('credit_debit_notes.show', compact('note', 'tenant'));
    }

    /**
     * Printable Voucher View
     */
    public function print($id)
    {
        $tenantId = TenantManager::getTenantId();
        $tenant = TenantManager::getTenant();
        if (! $tenantId || ! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $note = CreditDebitNote::with(['customer', 'invoice', 'items.product', 'createdByUser'])
            ->where('tenant_id', $tenantId)
            ->findOrFail($id);

        return view('credit_debit_notes.print', compact('note', 'tenant'));
    }

    /**
     * Cancel an issued Credit or Debit Note safely
     */
    public function cancel(Request $request, $id)
    {
        $tenantId = $this->authorizeAdminAction('Unauthorized: Only organization administrators can cancel credit or debit notes.');

        DB::beginTransaction();
        try {
            $note = CreditDebitNote::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);

            if ($note->status === CreditDebitNote::STATUS_CANCELLED) {
                DB::rollBack();

                return back()->with('info', "Note '{$note->note_number}' is already cancelled.");
            }

            // Lock linked invoice under consistent lock hierarchy: Invoice first, Customer second
            $inv = null;
            if ($note->invoice_id) {
                $inv = Invoice::where('id', $note->invoice_id)->lockForUpdate()->first();
            }

            // If cancelling a debit note, verify that recorded payments don't exceed resulting invoice total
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

            // Reconcile customer balances
            if ($note->customer_id) {
                $cust = Customer::where('id', $note->customer_id)->lockForUpdate()->first();
                if ($cust) {
                    $cust->recalculateOutstandingAmount();
                }
            }

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            return back()->with('success', "✓ {$note->type_label} '{$note->note_number}' has been cancelled.");
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to cancel note #{$id}: ".$e->getMessage());

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to cancel note'));
        }
    }
}
