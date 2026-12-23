<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class QuotationController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Quotation::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $search = trim((string) $request->query('q', ''));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));

        $allQuotes = Quotation::all();
        $totalQuotationsCount = $allQuotes->count();
        $sentCount = $allQuotes->whereIn('status', ['SENT', 'DRAFT'])->count();
        $acceptedCount = $allQuotes->where('status', 'ACCEPTED')->count();
        $totalQuotedValue = (float) $allQuotes->sum('total_amount');

        $query = Quotation::with(['customer', 'lead', 'salesperson', 'items.product'])
            ->orderByDesc('quotation_date')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('quotation_number', 'like', "%{$search}%")
                    ->orWhere('recipient_company', 'like', "%{$search}%")
                    ->orWhere('recipient_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%"))
                    ->orWhereHas('items.product', fn ($pq) => $pq->where('product_name', 'like', "%{$search}%"));
            });
        }

        if ($status !== 'ALL' && in_array($status, ['DRAFT', 'SENT', 'ACCEPTED', 'REJECTED', 'EXPIRED'], true)) {
            $query->where('status', $status);
        }

        $quotations = $query->paginate(15)->withQueryString();

        $products = Product::where('is_active', true)->orderBy('product_name')->get();
        $customers = Customer::orderBy('company_name')->get();
        $leads = Lead::orderBy('company_name')->get();
        $salespeople = auth()->user()?->isAdmin()
            ? User::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'public_id', 'name'])
            : collect();

        return view('quotations.index', compact(
            'quotations',
            'products',
            'customers',
            'leads',
            'salespeople',
            'search',
            'status',
            'totalQuotationsCount',
            'sentCount',
            'acceptedCount',
            'totalQuotedValue'
        ));
    }

    public function show(Quotation $quotation)
    {
        $this->authorize('view', $quotation);

        $quotation->load(['customer', 'lead', 'salesperson', 'items.product']);

        $customers = Customer::orderBy('company_name')->get();
        $products = Product::where('is_active', true)->orderBy('product_name')->get();

        return view('quotations.show', compact('quotation', 'customers', 'products'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Quotation::class);

        $tenantId = TenantManager::getTenantId();
        $tenant = TenantManager::getTenant();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $this->normalizeQuotationInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'lead_id' => ['nullable', Rule::exists('leads', 'id')->where('tenant_id', $tenantId)],
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'recipient_company' => 'required|string|max:255',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:30',
            'recipient_email' => 'nullable|email|max:255',
            'validity_days' => 'nullable|integer|min:1|max:365',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'payment_terms' => 'nullable|string',
            'freight_terms' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0.01',
            'items.*.packaging' => 'nullable|string|max:100',
        ]);

        $hasExplicitGstRate = array_key_exists('gst_rate', $validated)
            && $validated['gst_rate'] !== null
            && $validated['gst_rate'] !== '';
        $explicitGstRate = $hasExplicitGstRate ? round((float) $validated['gst_rate'], 2) : null;

        $productIds = collect($validated['items'])->pluck('product_id')->unique()->values();
        $productsMap = Product::where('tenant_id', $tenantId)->whereIn('id', $productIds)->get()->keyBy('id');

        $subtotal = 0.0;
        $taxAmount = 0.0;
        $preparedItems = [];

        foreach ($validated['items'] as $it) {
            $qty = (float) $it['quantity'];
            $rate = (float) $it['rate'];
            $amt = round($qty * $rate, 2);
            $product = $productsMap->get((int) $it['product_id']);

            if ($explicitGstRate !== null) {
                $itemRate = $explicitGstRate;
            } elseif ($product && $product->tax_rate_percent !== null) {
                $itemRate = (float) $product->tax_rate_percent;
            } else {
                $itemRate = 5.00;
            }

            $itemTax = round($amt * ($itemRate / 100), 2);
            $subtotal += $amt;
            $taxAmount += $itemTax;

            $preparedItems[] = [
                'product_id' => (int) $it['product_id'],
                'quantity' => $qty,
                'uom' => $product?->uom ?: 'KG',
                'rate' => $rate,
                'amount' => $amt,
                'packaging' => $it['packaging'] ?? ($product?->packaging ?: '25 KG HDPE Bag with Poly Liner'),
            ];
        }

        $subtotal = round($subtotal, 2);
        $taxAmount = round($taxAmount, 2);
        $totalAmount = round($subtotal + $taxAmount, 2);

        $effectiveGstRate = $explicitGstRate !== null
            ? $explicitGstRate
            : ($subtotal > 0 ? round(($taxAmount / $subtotal) * 100, 2) : 5.00);

        $validityDays = (int) ($validated['validity_days'] ?? 14);
        $salespersonId = auth()->id();
        if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
            $salespersonId = (int) $validated['salesperson_id'];
        }

        DB::beginTransaction();
        try {
            $prefix = $tenant && ! empty($tenant->quotation_prefix) ? $tenant->quotation_prefix : 'QUO';
            $quoteNumber = $this->generateNextQuotationNumber($prefix, $tenantId);

            $quotation = Quotation::create([
                'tenant_id' => $tenantId,
                'salesperson_id' => $salespersonId,
                'customer_id' => $validated['customer_id'] ?? null,
                'lead_id' => $validated['lead_id'] ?? null,
                'quotation_number' => $quoteNumber,
                'quotation_date' => Carbon::today(),
                'valid_until' => Carbon::today()->addDays($validityDays),
                'recipient_company' => $validated['recipient_company'],
                'recipient_name' => $validated['recipient_name'] ?? null,
                'recipient_phone' => $validated['recipient_phone'] ?? null,
                'recipient_email' => $validated['recipient_email'] ?? null,
                'subtotal' => $subtotal,
                'tax_rate' => $effectiveGstRate,
                'gst_rate' => $effectiveGstRate,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'status' => 'SENT',
                'payment_terms' => $validated['payment_terms'] ?? '100% advance or Letter of Credit at sight',
                'freight_terms' => $validated['freight_terms'] ?? 'Ex-Factory Mahuva / FOB Mundra Port',
                'delivery_timeline' => $validated['delivery_timeline'] ?? '7 to 10 days from PO confirmation',
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($preparedItems as $pItem) {
                $pItem['tenant_id'] = $tenantId;
                $pItem['quotation_id'] = $quotation->id;
                QuotationItem::create($pItem);
            }

            DB::commit();

            return redirect()->route('quotations.show', $quotation)->with('success', "✓ Quotation {$quotation->quotation_number} generated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to generate quotation: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to generate quotation: '.$e->getMessage());
        }
    }

    public function update(Request $request, Quotation $quotation)
    {
        $this->authorize('update', $quotation);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $this->normalizeQuotationInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'lead_id' => ['nullable', Rule::exists('leads', 'id')->where('tenant_id', $tenantId)],
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'recipient_company' => 'required|string|max:255',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:30',
            'recipient_email' => 'nullable|email|max:255',
            'validity_days' => 'nullable|integer|min:1|max:365',
            'gst_rate' => 'nullable|numeric|min:0|max:100',
            'payment_terms' => 'nullable|string',
            'freight_terms' => 'nullable|string',
            'delivery_timeline' => 'nullable|string',
            'status' => 'nullable|in:DRAFT,SENT,ACCEPTED,REJECTED,EXPIRED',
            'notes' => 'nullable|string',
            'items' => 'nullable|array|min:1',
            'items.*.product_id' => ['required_with:items', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => 'required_with:items|numeric|min:0.01',
            'items.*.rate' => 'required_with:items|numeric|min:0.01',
            'items.*.packaging' => 'nullable|string|max:100',
        ]);

        DB::beginTransaction();
        try {
            $hasExplicitGstRate = array_key_exists('gst_rate', $validated)
                && $validated['gst_rate'] !== null
                && $validated['gst_rate'] !== '';

            $updateData = [
                'recipient_company' => $validated['recipient_company'],
                'recipient_name' => $validated['recipient_name'] ?? null,
                'recipient_phone' => $validated['recipient_phone'] ?? null,
                'recipient_email' => $validated['recipient_email'] ?? null,
                'payment_terms' => $validated['payment_terms'] ?? $quotation->payment_terms,
                'freight_terms' => $validated['freight_terms'] ?? $quotation->freight_terms,
                'delivery_timeline' => $validated['delivery_timeline'] ?? $quotation->delivery_timeline,
                'status' => $validated['status'] ?? $quotation->status,
                'notes' => $validated['notes'] ?? $quotation->notes,
            ];

            if (array_key_exists('customer_id', $validated)) {
                $updateData['customer_id'] = $validated['customer_id'];
            }
            if (array_key_exists('lead_id', $validated)) {
                $updateData['lead_id'] = $validated['lead_id'];
            }
            if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
                $updateData['salesperson_id'] = (int) $validated['salesperson_id'];
            }
            if (! empty($validated['validity_days'])) {
                $baseDate = $quotation->quotation_date ? $quotation->quotation_date->copy() : Carbon::today();
                $updateData['valid_until'] = $baseDate->addDays((int) $validated['validity_days']);
            }

            if (! empty($validated['items'])) {
                $productIds = collect($validated['items'])->pluck('product_id')->unique()->values();
                $productsMap = Product::where('tenant_id', $tenantId)->whereIn('id', $productIds)->get()->keyBy('id');

                $quotation->items()->delete();
                $subtotal = 0.0;
                $taxAmount = 0.0;

                foreach ($validated['items'] as $it) {
                    $qty = (float) $it['quantity'];
                    $rate = (float) $it['rate'];
                    $amt = round($qty * $rate, 2);
                    $product = $productsMap->get((int) $it['product_id']);

                    $itemRate = $hasExplicitGstRate
                        ? (float) $validated['gst_rate']
                        : (($product && $product->tax_rate_percent !== null) ? (float) $product->tax_rate_percent : (float) ($quotation->gst_rate ?? 5.00));

                    $subtotal += $amt;
                    $taxAmount += round($amt * ($itemRate / 100), 2);

                    QuotationItem::create([
                        'tenant_id' => $tenantId,
                        'quotation_id' => $quotation->id,
                        'product_id' => (int) $it['product_id'],
                        'quantity' => $qty,
                        'uom' => $product?->uom ?: 'KG',
                        'rate' => $rate,
                        'amount' => $amt,
                        'packaging' => $it['packaging'] ?? ($product?->packaging ?: '25 KG HDPE Bag with Poly Liner'),
                    ]);
                }

                $subtotal = round($subtotal, 2);
                $taxAmount = round($taxAmount, 2);
                $effectiveGstRate = $hasExplicitGstRate
                    ? round((float) $validated['gst_rate'], 2)
                    : ($subtotal > 0 ? round(($taxAmount / $subtotal) * 100, 2) : (float) ($quotation->gst_rate ?? 5.00));

                $updateData['subtotal'] = $subtotal;
                $updateData['gst_rate'] = $effectiveGstRate;
                $updateData['tax_rate'] = $effectiveGstRate;
                $updateData['tax_amount'] = $taxAmount;
                $updateData['total_amount'] = round($subtotal + $taxAmount, 2);
            } elseif ($hasExplicitGstRate) {
                $gstRate = round((float) $validated['gst_rate'], 2);
                $subtotal = (float) $quotation->subtotal;
                $taxAmount = round($subtotal * ($gstRate / 100), 2);

                $updateData['gst_rate'] = $gstRate;
                $updateData['tax_rate'] = $gstRate;
                $updateData['tax_amount'] = $taxAmount;
                $updateData['total_amount'] = round($subtotal + $taxAmount, 2);
            }

            $quotation->update($updateData);
            DB::commit();

            return back()->with('success', "✓ Quotation {$quotation->quotation_number} updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update quotation #{$quotation->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to update quotation: '.$e->getMessage());
        }
    }

    public function destroy(Quotation $quotation)
    {
        $this->authorize('delete', $quotation);

        $num = $quotation->quotation_number;

        DB::beginTransaction();
        try {
            $quotation->items()->delete();
            $quotation->delete();
            DB::commit();

            return redirect()->route('quotations.index')->with('success', "✓ Quotation {$num} deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete quotation #{$quotation->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete quotation: '.$e->getMessage());
        }
    }

    public function convert(Request $request, Quotation $quotation)
    {
        $this->authorize('convert', $quotation);
        $this->authorize('create', SalesOrder::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $quotation->load('items');

        $this->normalizeQuotationInputIdentifiers($request, $tenantId);

        $validated = $request->validate([
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
        ]);

        $customerId = $validated['customer_id'] ?? $quotation->customer_id;
        if (! $customerId) {
            return back()->with('error', 'Cannot convert to Sales Order: Quotation must be linked to a Customer Account first.');
        }

        $customer = Customer::where('tenant_id', $tenantId)->find($customerId);
        if (! $customer) {
            return back()->with('error', 'Selected customer does not belong to your workspace.');
        }

        DB::beginTransaction();
        try {
            $orderNo = $this->generateNextOrderNumber($tenantId);

            $order = SalesOrder::create([
                'tenant_id' => $tenantId,
                'salesperson_id' => $quotation->salesperson_id ?? auth()->id(),
                'order_number' => $orderNo,
                'po_number' => 'PO-'.$quotation->quotation_number,
                'po_date' => Carbon::today(),
                'customer_id' => $customer->id,
                'order_date' => Carbon::today(),
                'subtotal' => $quotation->subtotal,
                'tax_amount' => $quotation->tax_amount,
                'total_amount' => $quotation->total_amount,
                'balance_amount' => $quotation->total_amount,
                'payment_terms' => $quotation->payment_terms ?: '30 Days Credit',
                'status' => 'CONFIRMED',
                'notes' => "Converted from Quotation #{$quotation->quotation_number}.",
            ]);

            foreach ($quotation->items as $it) {
                SalesOrderItem::create([
                    'tenant_id' => $tenantId,
                    'sales_order_id' => $order->id,
                    'product_id' => $it->product_id,
                    'order_qty' => $it->quantity,
                    'rate' => $it->rate,
                    'order_value' => $it->amount,
                    'shipped_qty' => 0,
                    'balance_qty' => $it->quantity,
                    'status' => 'PENDING',
                ]);
            }

            $quotation->update([
                'status' => 'ACCEPTED',
                'customer_id' => $customer->id,
            ]);

            DB::commit();

            return redirect()->route('orders.index')->with('success', "✓ Quotation {$quotation->quotation_number} successfully converted to Sales Order {$orderNo}.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to convert quotation #{$quotation->id} to order: ".$e->getMessage(), [
                'exception' => $e,
                'customer_id' => $customer->id,
            ]);

            return back()->with('error', 'Failed to convert quotation to order: '.$e->getMessage());
        }
    }

    private function normalizeQuotationInputIdentifiers(Request $request, int $tenantId): void
    {
        $updates = [];

        if ($request->has('customer_id')) {
            $updates['customer_id'] = $this->resolveTenantRecordId(Customer::class, $request->input('customer_id'), $tenantId);
        }
        if ($request->has('lead_id')) {
            $updates['lead_id'] = $this->resolveTenantRecordId(Lead::class, $request->input('lead_id'), $tenantId);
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

    private function generateNextQuotationNumber(string $prefix, int $tenantId): string
    {
        $year = date('Y');
        $base = "{$prefix}-{$year}-";
        $existing = Quotation::where('tenant_id', $tenantId)
            ->where('quotation_number', 'like', $base.'%')
            ->pluck('quotation_number');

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
        } while (Quotation::where('tenant_id', $tenantId)->where('quotation_number', $candidate)->exists());

        return $candidate;
    }

    private function generateNextOrderNumber(int $tenantId): string
    {
        $base = 'SO-'.date('Ymd').'-';
        $existing = SalesOrder::where('tenant_id', $tenantId)
            ->where('order_number', 'like', $base.'%')
            ->pluck('order_number');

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
        } while (SalesOrder::where('tenant_id', $tenantId)->where('order_number', $candidate)->exists());

        return $candidate;
    }
}
