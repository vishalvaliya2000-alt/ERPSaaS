<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\TenantManager;
use App\Services\TenantSequenceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class QuotationController extends Controller
{
    public function index(Request $request)
    {
        $this->requireTenantContext();

        $search = trim((string) $request->query('q', ''));
        $status = strtoupper((string) $request->query('status', 'ALL'));

        $query = Quotation::with(['customer', 'lead', 'items.product'])
            ->orderByDesc('quotation_date');

        if ($status !== '' && $status !== 'ALL') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('quotation_number', 'like', "%{$search}%")
                    ->orWhere('recipient_company', 'like', "%{$search}%")
                    ->orWhere('recipient_name', 'like', "%{$search}%");
            });
        }

        $quotations = $query->paginate(25)->withQueryString();

        $products = Product::where('is_active', true)->get();
        $customers = Customer::all();
        $leads = Lead::all();

        return view('quotations.index', compact('quotations', 'products', 'customers', 'leads', 'search', 'status'));
    }

    public function show($id)
    {
        $tenantId = $this->requireTenantContext();
        $quotation = Quotation::with(['customer', 'lead', 'items.product'])->findOrFail($id);
        $this->assertSameTenant($quotation, $tenantId);
        $customers = Customer::orderBy('company_name')->get();

        return view('quotations.show', compact('quotation', 'customers'));
    }

    public function store(Request $request)
    {
        $tenantId = $this->authorizeEffectiveRoles('SALES', 'Unauthorized: You do not have permission to create quotations.');

        $validated = $request->validate([
            'customer_id' => ['nullable', $this->tenantExists('customers', 'id', $tenantId)],
            'lead_id' => ['nullable', $this->tenantExists('leads', 'id', $tenantId)],
            'recipient_company' => 'required_without:customer_id|nullable|string|max:255',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:30',
            'recipient_email' => 'nullable|email|max:255',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'payment_terms' => 'nullable|string',
            'freight_terms' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', $this->tenantExists('products', 'id', $tenantId)],
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0.01',
            'items.*.packaging' => 'nullable|string|max:100',
        ]);

        $customer = ! empty($validated['customer_id'])
            ? Customer::where('tenant_id', $tenantId)->findOrFail($validated['customer_id'])
            : null;
        $lead = ! empty($validated['lead_id'])
            ? Lead::where('tenant_id', $tenantId)->findOrFail($validated['lead_id'])
            : null;

        $recipientCompany = trim((string) ($validated['recipient_company'] ?? ''));
        if ($recipientCompany === '' && $customer) {
            $recipientCompany = $customer->company_name;
        }
        if ($recipientCompany === '' && $lead) {
            $recipientCompany = $lead->company_name;
        }

        $subtotal = 0.0;
        foreach ($validated['items'] as $it) {
            $subtotal += round((float) $it['quantity'] * (float) $it['rate'], 2);
        }
        $subtotal = round($subtotal, 2);
        $taxRate = isset($validated['tax_rate']) && $validated['tax_rate'] !== null && $validated['tax_rate'] !== ''
            ? round((float) $validated['tax_rate'], 2)
            : 5.00;
        $taxAmount = round($subtotal * ($taxRate / 100), 2);
        $totalAmount = round($subtotal + $taxAmount, 2);

        $tenant = TenantManager::getTenant();
        $prefix = $tenant ? $tenant->quotation_prefix : 'QUO';

        DB::beginTransaction();
        try {
            $quoteNumber = TenantSequenceService::nextNumber(
                $tenantId,
                'quotations',
                'quotation_number',
                $prefix.'-'.date('Y'),
                3
            );

            $quotation = Quotation::create([
                'quotation_number' => $quoteNumber,
                'quotation_date' => Carbon::today(),
                'valid_until' => Carbon::today()->addDays(14),
                'customer_id' => $customer?->id,
                'lead_id' => $lead?->id,
                'recipient_company' => $recipientCompany,
                'recipient_name' => $validated['recipient_name'] ?? $customer?->primary_contact_person ?? $lead?->contact_person,
                'recipient_phone' => $validated['recipient_phone'] ?? $customer?->primary_phone ?? $lead?->phone,
                'recipient_email' => $validated['recipient_email'] ?? $customer?->primary_email ?? $lead?->email,
                'subtotal' => $subtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'status' => 'SENT',
                'payment_terms' => $validated['payment_terms'] ?? '100% advance or Letter of Credit at sight',
                'freight_terms' => $validated['freight_terms'] ?? 'Ex-Factory Mahuva / FOB Mundra Port',
                'delivery_timeline' => $validated['delivery_timeline'] ?? '7 to 10 days from PO confirmation',
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($validated['items'] as $it) {
                $qty = (float) $it['quantity'];
                $rate = (float) $it['rate'];
                $amt = round($qty * $rate, 2);
                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'product_id' => $it['product_id'],
                    'quantity' => $qty,
                    'uom' => 'KG',
                    'rate' => $rate,
                    'amount' => $amt,
                    'packaging' => ! empty($it['packaging']) ? $it['packaging'] : '25 KG HDPE Bag with Poly Liner',
                ]);
            }

            DB::commit();

            return redirect()->route('quotations.show', $quotation->id)->with('success', "✓ Quotation {$quotation->quotation_number} generated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to generate quotation: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to generate quotation'));
        }
    }

    public function update(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles('SALES', 'Unauthorized: You do not have permission to update quotations.');
        $quotation = Quotation::findOrFail($id);
        $this->assertSameTenant($quotation, $tenantId);

        $validated = $request->validate([
            'recipient_company' => 'required|string|max:255',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:30',
            'recipient_email' => 'nullable|email|max:255',
            'payment_terms' => 'nullable|string',
            'freight_terms' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'status' => 'nullable|string|max:50',
        ]);

        DB::beginTransaction();
        try {
            $quotation->update($validated);
            DB::commit();

            return back()->with('success', "✓ Quotation {$quotation->quotation_number} updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update quotation #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to update quotation'));
        }
    }

    public function destroy($id)
    {
        $tenantId = $this->authorizeAdminAction('Unauthorized: Only organization administrators can delete quotations.');
        $quotation = Quotation::findOrFail($id);
        $this->assertSameTenant($quotation, $tenantId);
        $num = $quotation->quotation_number;

        DB::beginTransaction();
        try {
            $quotation->items()->delete();
            $quotation->delete();
            DB::commit();

            return redirect()->route('quotations.index')->with('success', "✓ Quotation {$num} deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete quotation #{$id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to delete quotation'));
        }
    }

    public function convert(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles('SALES', 'Unauthorized: You do not have permission to convert quotations to sales orders.');
        $quotation = Quotation::with('items')->findOrFail($id);
        $this->assertSameTenant($quotation, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['nullable', $this->tenantExists('customers', 'id', $tenantId)],
        ]);

        if (! $quotation->customer_id && empty($validated['customer_id'])) {
            return back()->with('error', 'Cannot convert to Sales Order: Quotation must be linked to a Customer Account first.');
        }

        $customerId = $validated['customer_id'] ?? $quotation->customer_id;
        $customer = Customer::where('tenant_id', $tenantId)->findOrFail($customerId);
        $customerId = $customer->id;

        DB::beginTransaction();
        try {
            $lockedQuotation = Quotation::with('items')
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (in_array(strtoupper((string) $lockedQuotation->status), ['ACCEPTED', 'CONVERTED'], true)) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Quotation {$lockedQuotation->quotation_number} has already been converted to a Sales Order.");
            }

            if ($lockedQuotation->items->isEmpty()) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Quotation {$lockedQuotation->quotation_number} has no line items to convert.");
            }

            $orderNo = TenantSequenceService::nextNumber(
                $tenantId,
                'sales_orders',
                'order_number',
                'SO-'.date('Ymd'),
                3
            );

            $subtotal = round((float) $lockedQuotation->subtotal, 2);
            $taxAmount = round((float) $lockedQuotation->tax_amount, 2);
            $totalAmount = round((float) $lockedQuotation->total_amount, 2);

            $order = SalesOrder::create([
                'tenant_id' => $tenantId,
                'order_number' => $orderNo,
                'po_number' => 'PO-'.$lockedQuotation->quotation_number,
                'po_date' => Carbon::today(),
                'customer_id' => $customerId,
                'order_date' => Carbon::today(),
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'balance_amount' => $totalAmount,
                'payment_terms' => $lockedQuotation->payment_terms ?: '30 Days Credit',
                'status' => 'CONFIRMED',
                'notes' => "Converted from Quotation #{$lockedQuotation->quotation_number}.",
            ]);

            foreach ($lockedQuotation->items as $it) {
                $qty = (float) $it->quantity;
                $rate = (float) $it->rate;
                $amt = round((float) $it->amount, 2);
                SalesOrderItem::create([
                    'tenant_id' => $tenantId,
                    'sales_order_id' => $order->id,
                    'product_id' => $it->product_id,
                    'order_qty' => $qty,
                    'rate' => $rate,
                    'order_value' => $amt,
                    'shipped_qty' => 0,
                    'balance_qty' => $qty,
                    'status' => 'PENDING',
                ]);
            }

            $lockedQuotation->update([
                'customer_id' => $customerId,
                'status' => 'ACCEPTED',
            ]);

            DB::commit();

            return redirect()->route('orders.index')->with('success', "✓ Quotation {$lockedQuotation->quotation_number} successfully converted to Sales Order {$orderNo}.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to convert quotation #{$id} to order: ".$e->getMessage(), [
                'exception' => $e,
                'customer_id' => $customerId,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to convert quotation to order'));
        }
    }
}
