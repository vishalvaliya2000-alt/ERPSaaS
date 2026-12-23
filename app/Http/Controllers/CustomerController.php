<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReorderOpportunityService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Customer::class);

        $query = Customer::with([
            'salesperson',
            'contacts',
            'salesOrders.items.product',
            'salesOrders.items.shipmentItems.shipment',
            'salesOrders.paymentReceipts',
            'invoices.creditDebitNotes',
            'paymentReceipts',
            'creditDebitNotes',
            'followups',
            'aiInsights',
        ]);

        // Search by company, trade name, customer code, GSTIN, contact person, phone, email, city
        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                    ->orWhere('trade_name', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%")
                    ->orWhere('gst_number', 'like', "%{$search}%")
                    ->orWhere('primary_contact_person', 'like', "%{$search}%")
                    ->orWhere('primary_phone', 'like', "%{$search}%")
                    ->orWhere('primary_email', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        // Filter by stage
        $stage = $request->input('stage');
        if ($stage && $stage !== 'ALL') {
            $query->where('stage', $stage);
        }

        // Filter by health score
        $health = $request->input('health_score');
        if ($health && $health !== 'ALL') {
            $query->where('health_score', $health);
        }

        // Sort
        $sort = $request->input('sort', 'latest');
        match ($sort) {
            'name_asc' => $query->orderBy('company_name', 'asc'),
            'name_desc' => $query->orderBy('company_name', 'desc'),
            'revenue_desc' => $query->orderByDesc('total_revenue'),
            'outstanding_desc' => $query->orderByDesc('outstanding_amount'),
            'oldest' => $query->orderBy('created_at', 'asc'),
            default => $query->orderByDesc('created_at'),
        };

        $customers = $query->paginate(12)->withQueryString();

        $cardSummaries = [];
        foreach ($customers as $cust) {
            $cardSummaries[$cust->id] = $this->buildCustomerCardSummary($cust);
        }

        $tenantId = TenantManager::getTenantId();
        $nextCustomerCode = Customer::generateNextCode($tenantId);

        $totalRevenue = (float) Customer::sum('total_revenue');
        if ($totalRevenue <= 0) {
            $totalRevenue = (float) Invoice::sum('total_amount');
        }

        $totalCustomers = $customers->total();
        if ($search || ($stage && $stage !== 'ALL') || ($health && $health !== 'ALL')) {
            $totalCustomers = Customer::count();
        }

        $metrics = [
            'total_customers' => $totalCustomers,
            'total_revenue' => $totalRevenue,
            'total_outstanding' => $this->computeTenantTotalOutstanding(),
        ];

        $tenantUsers = $tenantId
            ? User::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role'])
            : collect();

        return view('customers.index', compact(
            'customers',
            'cardSummaries',
            'nextCustomerCode',
            'metrics',
            'search',
            'stage',
            'health',
            'sort',
            'tenantUsers'
        ));
    }

    public function show(Customer $customer)
    {
        $this->authorize('view', $customer);

        $customer->load([
            'salesperson',
            'contacts',
            'salesOrders' => function ($q) {
                $q->with([
                    'items.product.category',
                    'items.shipmentItems.shipment',
                    'shipments.items.salesOrderItem.product',
                    'shipments.lrDocument.activeVersion',
                    'poDocument.activeVersion',
                    'documents.activeVersion',
                    'paymentReceipts',
                ])->orderByDesc('order_date');
            },
            'invoices' => function ($q) {
                $q->with([
                    'items.product',
                    'receipts',
                    'creditDebitNotes',
                    'invoiceDocument.activeVersion',
                    'documents.activeVersion',
                ])->orderByDesc('invoice_date');
            },
            'paymentReceipts' => function ($q) {
                $q->with(['salesOrder', 'invoice'])->orderByDesc('receipt_date');
            },
            'creditDebitNotes' => function ($q) {
                $q->with('invoice')->orderByDesc('note_date');
            },
            'quotations.items.product',
            'samples.product',
            'documents' => function ($q) {
                $q->with(['activeVersion', 'versions.uploadedByUser', 'salesOrder', 'commercialShipment', 'invoice', 'createdByUser'])
                    ->orderByDesc('document_date')
                    ->orderByDesc('id');
            },
            'followups' => fn ($q) => $q->orderBy('due_date'),
            'activities' => fn ($q) => $q->orderByDesc('occurred_at'),
            'aiInsights',
            'reorderOpportunities' => fn ($q) => $q->with(['product', 'salesOrder', 'assignedUser'])->orderByDesc('updated_at'),
        ]);

        // Read-only outstanding computation (never write DB on GET)
        $unadjustedAdvances = $this->computeUnadjustedAdvances($customer);
        $netOutstanding = $this->computeReadOnlyNetOutstanding($customer, $unadjustedAdvances);

        // Cash/bank received payments excluding internal ADVANCE_OFFSET rows to avoid double-counting
        $totalReceivedPayments = round((float) $customer->paymentReceipts
            ->filter(fn ($r) => strtoupper((string) $r->payment_mode) !== 'ADVANCE_OFFSET')
            ->sum('amount_received'), 2);

        $totalAdvanceOffsets = round((float) $customer->paymentReceipts
            ->filter(fn ($r) => strtoupper((string) $r->payment_mode) === 'ADVANCE_OFFSET')
            ->sum('amount_received'), 2);

        // Date range filter for analytics & charts
        $request = request();
        $dateFilter = $this->resolveAnalyticsDateFilter($customer, $request);

        // Demand insights, profitability, chart datasets & reorder opportunities
        $demandInsights = $this->buildDemandInsights($customer, $dateFilter);
        $profitabilityRows = $this->buildProfitabilityAnalysis($customer);
        $chartData = $this->buildCustomerChartsData($customer, $dateFilter);

        $tenant = TenantManager::getTenant() ?? Tenant::find($customer->tenant_id);
        $reorderService = app(ReorderOpportunityService::class);
        $reorderThresholdPct = $tenant ? $reorderService->getThresholdPercent($tenant) : ReorderOpportunityService::DEFAULT_THRESHOLD_PCT;
        $reorderData = $this->buildReorderSectionData($customer, $reorderThresholdPct);

        $products = Product::with('category')->where('is_active', true)->orderBy('product_name')->get();
        $tenantId = $customer->tenant_id ?: TenantManager::getTenantId();
        $tenantUsers = $tenantId
            ? User::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role'])
            : collect();

        $lastInvoice = $customer->invoices->sortByDesc(fn ($inv) => ($inv->invoice_date?->timestamp ?? 0).'-'.$inv->id)->first();
        $overdueInvoices = $customer->invoices->filter(
            fn ($inv) => $inv->adjusted_balance_due > 0 && $inv->due_date && $inv->due_date->isPast()
        );
        $overdueAmount = round((float) $overdueInvoices->sum('adjusted_balance_due'), 2);

        return view('customers.show', compact(
            'customer',
            'products',
            'tenantUsers',
            'netOutstanding',
            'unadjustedAdvances',
            'totalReceivedPayments',
            'totalAdvanceOffsets',
            'dateFilter',
            'demandInsights',
            'profitabilityRows',
            'chartData',
            'reorderThresholdPct',
            'reorderData',
            'lastInvoice',
            'overdueInvoices',
            'overdueAmount'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Customer::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'customer_code' => 'nullable|string|max:50',
            'company_name' => 'nullable|string|max:255',
            'legal_name' => 'nullable|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'gst_number' => 'nullable|string|max:20',
            'pan_number' => 'nullable|string|max:20',
            'primary_contact_person' => 'nullable|string|max:255',
            'primary_phone' => 'nullable|string|max:30',
            'primary_email' => 'nullable|email|max:255',
            'address_line' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'pincode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'website' => 'nullable|string|max:255',
            'payment_terms_days' => 'nullable|integer|min:0|max:365',
            'stage' => 'nullable|string|in:ACTIVE,FIRST_ORDER,DORMANT,LEAD,CHURN_RISK,REPEAT_CUSTOMER,TRIAL,QUOTED,NEGOTIATION',
            'notes' => 'nullable|string',
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)->where('is_active', true)],
        ]);

        $legalName = trim($validated['legal_name'] ?? ($validated['company_name'] ?? ''));
        if (empty($legalName)) {
            return back()->withInput()->withErrors(['company_name' => 'Legal Name of Business is required.']);
        }

        $tradeName = ! empty($validated['trade_name']) ? trim($validated['trade_name']) : null;
        $gstNumber = ! empty($validated['gst_number']) ? strtoupper(trim($validated['gst_number'])) : null;

        if (empty($request->confirm_duplicate)) {
            $duplicateQuery = Customer::where(function ($q) use ($legalName, $tradeName, $gstNumber) {
                $q->where('company_name', $legalName);

                if (! empty($tradeName)) {
                    $q->orWhere('trade_name', $tradeName);
                }

                if (! empty($gstNumber)) {
                    $q->orWhere('gst_number', $gstNumber);
                }
            });

            if ($duplicateQuery->exists()) {
                return back()
                    ->withInput()
                    ->with('error', "A customer with this Legal Name, Trade Name, or GSTIN already exists. To proceed anyway, please check 'Confirm Duplicate' and submit again.")
                    ->with('requires_duplicate_confirmation', true);
            }
        }

        if (! empty($validated['customer_code'])) {
            $code = trim($validated['customer_code']);
            if (Customer::where('customer_code', $code)->exists()) {
                return back()
                    ->withInput()
                    ->withErrors(['customer_code' => "Customer Code '{$code}' is already in use in your account. Please use a unique code or leave blank to auto-generate."]);
            }
        } else {
            $code = Customer::generateNextCode($tenantId);
        }

        $salespersonId = auth()->id();
        if (! empty($validated['salesperson_id']) && auth()->user()?->isAdmin()) {
            $salespersonId = (int) $validated['salesperson_id'];
        }

        DB::beginTransaction();
        try {
            $customer = Customer::create([
                'tenant_id' => $tenantId,
                'salesperson_id' => $salespersonId,
                'customer_code' => $code,
                'company_name' => $legalName,
                'trade_name' => $tradeName,
                'gst_number' => $gstNumber,
                'pan_number' => $validated['pan_number'] ?? null,
                'primary_contact_person' => $validated['primary_contact_person'] ?? null,
                'primary_phone' => $validated['primary_phone'] ?? null,
                'primary_email' => $validated['primary_email'] ?? null,
                'address_line' => $validated['address_line'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? 'Gujarat',
                'pincode' => $validated['pincode'] ?? null,
                'country' => $validated['country'] ?? 'India',
                'website' => $validated['website'] ?? null,
                'payment_terms_days' => $validated['payment_terms_days'] ?? 30,
                'notes' => $validated['notes'] ?? null,
                'stage' => $validated['stage'] ?? 'ACTIVE',
            ]);

            if (! empty($validated['primary_contact_person'])) {
                Contact::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customer->id,
                    'name' => $validated['primary_contact_person'],
                    'phone' => $validated['primary_phone'] ?? null,
                    'email' => $validated['primary_email'] ?? null,
                    'is_primary' => true,
                ]);
            }

            DB::commit();

            return redirect()->route('customers.show', $customer)->with('success', "✓ Customer '{$customer->company_name}' created successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create customer: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['password']),
            ]);

            return back()->withInput()->with('error', 'Failed to create customer: '.$e->getMessage());
        }
    }

    public function update(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $tenantId = $customer->tenant_id ?: TenantManager::getTenantId();

        $validated = $request->validate([
            'company_name' => 'nullable|string|max:255',
            'legal_name' => 'nullable|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'gst_number' => 'nullable|string|max:20',
            'pan_number' => 'nullable|string|max:20',
            'primary_contact_person' => 'nullable|string|max:255',
            'primary_phone' => 'nullable|string|max:30',
            'primary_email' => 'nullable|email|max:255',
            'address_line' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'pincode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'website' => 'nullable|string|max:255',
            'payment_terms_days' => 'nullable|integer|min:0|max:365',
            'stage' => 'nullable|string|in:ACTIVE,FIRST_ORDER,DORMANT,LEAD,CHURN_RISK,REPEAT_CUSTOMER,TRIAL,QUOTED,NEGOTIATION',
            'health_score' => 'nullable|string|in:HEALTHY,NEEDS_ATTENTION,AT_RISK,DORMANT',
            'notes' => 'nullable|string',
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('tenant_id', $tenantId)->where('is_active', true)],
        ]);

        if (! empty($validated['legal_name'])) {
            $validated['company_name'] = $validated['legal_name'];
            unset($validated['legal_name']);
        }

        if (isset($validated['gst_number'])) {
            $validated['gst_number'] = strtoupper(trim((string) $validated['gst_number'])) ?: null;
        }

        if (! auth()->user()?->isAdmin()) {
            unset($validated['salesperson_id']);
        }

        DB::beginTransaction();
        try {
            $customer->update($validated);
            DB::commit();

            return back()->with('success', "✓ Customer '{$customer->company_name}' updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update customer #{$customer->id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to update customer: '.$e->getMessage());
        }
    }

    public function destroy(Customer $customer)
    {
        $this->authorize('delete', $customer);

        $customerId = $customer->id;
        $logoPath = $customer->logo_path;

        DB::beginTransaction();
        try {
            // Pessimistic lock on customer row to prevent concurrent modifications
            $lockedCustomer = Customer::where('id', $customerId)->lockForUpdate()->firstOrFail();
            $name = $lockedCustomer->company_name;

            // Safe deletion guardrails: block deletion if any financial, commercial or operational dependency exists
            $reasons = [];

            if ($lockedCustomer->salesOrders()->count() > 0) {
                $reasons[] = 'associated sales orders';
            }

            if ($lockedCustomer->invoices()->count() > 0) {
                $reasons[] = 'associated invoices';
            }

            if ($lockedCustomer->paymentReceipts()->count() > 0) {
                $reasons[] = 'associated payment receipts';
            }

            if ($lockedCustomer->creditDebitNotes()->count() > 0) {
                $reasons[] = 'associated credit or debit notes';
            }

            if ($lockedCustomer->quotations()->count() > 0) {
                $reasons[] = 'associated quotations';
            }

            if ($lockedCustomer->samples()->count() > 0) {
                $reasons[] = 'associated samples';
            }

            if ($lockedCustomer->documents()->count() > 0) {
                $reasons[] = 'associated documents or files';
            }

            if ((float) $lockedCustomer->outstanding_amount > 0.00) {
                $reasons[] = 'an outstanding balance of ₹'.number_format((float) $lockedCustomer->outstanding_amount, 2);
            }

            if (! empty($reasons)) {
                DB::rollBack();
                $reasonText = implode(', ', $reasons);

                return back()->with('error', "Cannot delete customer '{$name}' because they have {$reasonText}.");
            }

            $lockedCustomer->contacts()->delete();
            $lockedCustomer->followups()->delete();
            $lockedCustomer->activities()->delete();
            $lockedCustomer->aiInsights()->delete();
            $lockedCustomer->delete();
            DB::commit();

            if (! empty($logoPath)) {
                $safeLogoPath = normalizeSafeStoragePath($logoPath);
                if ($safeLogoPath !== null) {
                    $disk = resolveStorageDiskForFile($safeLogoPath);
                    if (Storage::disk($disk)->exists($safeLogoPath)) {
                        Storage::disk($disk)->delete($safeLogoPath);
                    }
                }
            }

            return redirect()->route('customers.index')->with('success', "✓ Customer '{$name}' deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete customer #{$customerId}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete customer: '.$e->getMessage());
        }
    }

    public function logo(Customer $customer)
    {
        $this->authorize('view', $customer);

        if (empty($customer->logo_path)) {
            abort(404, 'Customer logo not found.');
        }

        $safePath = normalizeSafeStoragePath($customer->logo_path);
        if ($safePath === null) {
            abort(404, 'Customer logo path is invalid.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'Customer logo file not found.');
        }

        $mime = Storage::disk($disk)->mimeType($safePath) ?: 'application/octet-stream';
        if (in_array(strtolower((string) $mime), ['image/svg+xml', 'text/html', 'application/xhtml+xml'], true)) {
            $mime = 'application/octet-stream';
        }

        $stream = Storage::disk($disk)->readStream($safePath);
        if ($stream === false) {
            abort(404, 'Unable to read customer logo.');
        }

        $fileName = sanitizeDownloadFilename(basename($safePath), 'client-logo');

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function updateLogo(Request $request, Customer $customer)
    {
        $this->authorize('manageDocuments', $customer);

        $validated = $request->validate([
            'logo' => 'required_without:remove_logo|nullable|file|mimes:jpeg,png,webp,gif|max:2048',
            'remove_logo' => 'nullable|boolean',
        ]);

        $tenantId = $customer->tenant_id ?: TenantManager::getTenantId();
        $oldPath = $customer->logo_path;

        if ($request->boolean('remove_logo')) {
            $customer->update(['logo_path' => null]);

            if (! empty($oldPath)) {
                $safeOld = normalizeSafeStoragePath($oldPath);
                if ($safeOld !== null) {
                    $oldDisk = resolveStorageDiskForFile($safeOld);
                    if (Storage::disk($oldDisk)->exists($safeOld)) {
                        Storage::disk($oldDisk)->delete($safeOld);
                    }
                }
            }

            return back()->with('success', "✓ Client logo removed for '{$customer->company_name}'.");
        }

        $file = $request->file('logo');
        if (! $file) {
            throw ValidationException::withMessages(['logo' => 'Please select an image file to upload.']);
        }

        $imageInfo = @getimagesize($file->getPathname());
        $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1]) || ! in_array($imageInfo[2] ?? 0, $allowedImageTypes, true)) {
            throw ValidationException::withMessages(['logo' => 'The uploaded file must be a valid JPEG, PNG, WebP, or GIF image.']);
        }

        $disk = appStorageDisk();
        $storedPath = $file->store("tenants/{$tenantId}/customer-logos", $disk);

        try {
            $customer->update(['logo_path' => $storedPath]);
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($storedPath);
            Log::error("Failed to save customer logo #{$customer->id}: ".$e->getMessage(), ['exception' => $e]);

            return back()->with('error', 'Failed to update client logo.');
        }

        if (! empty($oldPath) && $oldPath !== $storedPath) {
            $safeOld = normalizeSafeStoragePath($oldPath);
            if ($safeOld !== null) {
                $oldDisk = resolveStorageDiskForFile($safeOld);
                if (Storage::disk($oldDisk)->exists($safeOld)) {
                    Storage::disk($oldDisk)->delete($safeOld);
                }
            }
        }

        return back()->with('success', "✓ Client logo updated for '{$customer->company_name}'.");
    }

    public function storeDocument(Request $request, Customer $customer)
    {
        $this->authorize('manageDocuments', $customer);

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'document_type' => 'nullable|string|in:CLIENT_DOC,PO,INVOICE,LR,OTHER',
            'document_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'files' => 'required_without:file|array|min:1|max:10',
            'files.*' => 'file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt|max:10240',
            'file' => 'required_without:files|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt|max:10240',
        ]);

        $uploadedFiles = $request->file('files', []);
        if (! is_array($uploadedFiles)) {
            $uploadedFiles = [$uploadedFiles];
        }
        if (empty($uploadedFiles) && $request->hasFile('file')) {
            $uploadedFiles = [$request->file('file')];
        }
        $uploadedFiles = array_values(array_filter($uploadedFiles));

        if (empty($uploadedFiles)) {
            throw ValidationException::withMessages(['files' => 'Please attach at least one document file.']);
        }

        $tenantId = $customer->tenant_id ?: TenantManager::getTenantId();
        $tenant = $tenantId ? Tenant::find($tenantId) : null;
        $disk = appStorageDisk();
        $docType = $validated['document_type'] ?? 'CLIENT_DOC';
        $docDate = ! empty($validated['document_date']) ? Carbon::parse($validated['document_date']) : Carbon::today();
        $baseTitle = trim((string) ($validated['title'] ?? ''));

        $storedFiles = [];
        $createdDocuments = [];

        DB::beginTransaction();
        try {
            $fileCount = count($uploadedFiles);

            foreach ($uploadedFiles as $idx => $file) {
                $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'document');
                $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
                $baseSlug = Str::slug(pathinfo($originalName, PATHINFO_FILENAME), '_') ?: 'client_doc';
                $storageFilename = "cdoc_{$tenantId}_{$baseSlug}_".Str::lower(Str::random(10)).'.'.$ext;
                $directory = "documents/{$tenantId}/clients/{$customer->public_id}";
                $storedPath = $file->storeAs($directory, $storageFilename, $disk);
                $storedFiles[] = $storedPath;

                $docTitle = $baseTitle !== ''
                    ? ($fileCount > 1 ? "{$baseTitle} — {$originalName}" : $baseTitle)
                    : $originalName;

                $docNumber = 'CDOC-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

                $document = BusinessDocument::create([
                    'tenant_id' => $tenantId,
                    'document_type' => $docType,
                    'title' => Str::limit($docTitle, 255, ''),
                    'document_number' => $docNumber,
                    'document_date' => $docDate,
                    'customer_id' => $customer->id,
                    'total_amount' => 0.00,
                    'taxable_amount' => 0.00,
                    'tax_amount' => 0.00,
                    'currency' => $tenant?->currency_code ?: 'INR',
                    'status' => 'VERIFIED',
                    'notes' => $validated['notes'] ?? null,
                    'extracted_metadata' => [
                        'source' => 'CLIENT_PROFILE_UPLOAD',
                        'original_file_name' => $originalName,
                        'file_index' => $idx + 1,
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
                    'file_size' => (int) $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                    'uploaded_by_user_id' => auth()->id(),
                    'change_note' => 'Client profile document upload',
                    'is_active' => true,
                ]);

                $createdDocuments[] = $document;
            }

            DB::commit();

            $count = count($createdDocuments);
            $msg = "✓ {$count} ".Str::plural('document', $count)." uploaded securely to '{$customer->company_name}' vault.";

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $msg,
                    'count' => $count,
                ]);
            }

            return back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            foreach ($storedFiles as $path) {
                Storage::disk($disk)->delete($path);
            }

            Log::error("Failed to store client documents for customer #{$customer->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to upload document(s).'], 500);
            }

            return back()->with('error', 'Failed to upload document(s): '.$e->getMessage());
        }
    }

    public function ledger(Request $request, Customer $customer)
    {
        $this->authorize('viewLedger', $customer);

        $ledgerData = $this->buildCustomerLedger($customer, $request);

        return view('customers.ledger', array_merge(['customer' => $customer], $ledgerData));
    }

    public function exportLedger(Request $request, Customer $customer)
    {
        $this->authorize('viewLedger', $customer);

        $ledgerData = $this->buildCustomerLedger($customer, $request);
        $fileName = sanitizeDownloadFilename(
            'ledger_'.($customer->customer_code ?: 'client').'_'.now()->format('Ymd_His').'.csv',
            'client-ledger.csv'
        );

        return response()->streamDownload(function () use ($customer, $ledgerData) {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM for clean Excel compatibility
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Client',
                $customer->company_name,
                'Code',
                $customer->customer_code,
                'Period',
                $ledgerData['period_label'],
            ]);
            fputcsv($handle, []);
            fputcsv($handle, [
                'Date',
                'Entry Type',
                'Reference No',
                'Linked Order / Invoice',
                'Particulars / Mode',
                'Debit (INR)',
                'Credit (INR)',
                'Running Balance (INR)',
            ]);

            fputcsv($handle, [
                $ledgerData['from'] ?: '—',
                'OPENING_BALANCE',
                'OPENING',
                '—',
                'Opening Balance brought forward before period',
                '0.00',
                '0.00',
                number_format($ledgerData['opening_balance'], 2, '.', ''),
            ]);

            foreach ($ledgerData['entries'] as $entry) {
                fputcsv($handle, [
                    $entry['date_display'],
                    $entry['type_label'],
                    $entry['reference'],
                    $entry['linked_ref'] ?: '—',
                    $entry['particulars'],
                    number_format((float) $entry['debit'], 2, '.', ''),
                    number_format((float) $entry['credit'], 2, '.', ''),
                    number_format((float) $entry['running_balance'], 2, '.', ''),
                ]);
            }

            fputcsv($handle, [
                $ledgerData['to'] ?: now()->format('d M Y'),
                'CLOSING_BALANCE',
                'CLOSING',
                '—',
                'Closing Balance as of end of period',
                number_format((float) $ledgerData['total_debits'], 2, '.', ''),
                number_format((float) $ledgerData['total_credits'], 2, '.', ''),
                number_format((float) $ledgerData['closing_balance'], 2, '.', ''),
            ]);

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function checkReorder(Request $request, Customer $customer)
    {
        $this->authorize('checkReorder', $customer);

        $opportunities = app(ReorderOpportunityService::class)->evaluateForCustomer($customer);
        $openCount = $opportunities->where('status', 'OPEN')->count();
        $totalCount = $opportunities->count();

        $message = $openCount > 0
            ? "✓ Reorder check complete: {$openCount} active reorder ".Str::plural('opportunity', $openCount)." flagged for {$customer->company_name}."
            : "✓ Reorder check complete for {$customer->company_name}: no new open reorder thresholds exceeded ({$totalCount} evaluated).";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'open_count' => $openCount,
                'total_count' => $totalCount,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Compute unadjusted advances across all sales orders without writing to DB.
     */
    protected function computeUnadjustedAdvances(Customer $customer): float
    {
        $total = 0.0;
        foreach ($customer->salesOrders as $so) {
            if ((float) $so->advance_received > 0) {
                $total += $so->unadjustedAdvanceAmount();
            }
        }

        return round($total, 2);
    }

    /**
     * Read-only calculation matching Customer::recalculateOutstandingAmount().
     */
    protected function computeReadOnlyNetOutstanding(Customer $customer, float $unadjustedAdvances): float
    {
        if (
            $customer->invoices->isEmpty()
            && $customer->creditDebitNotes->isEmpty()
            && $customer->salesOrders->isEmpty()
        ) {
            return max(0.0, round((float) $customer->outstanding_amount, 2));
        }

        $totalInvoiceDue = 0.0;
        foreach ($customer->invoices as $inv) {
            if (strtoupper((string) $inv->status) === 'CANCELLED') {
                continue;
            }
            $totalInvoiceDue += $inv->adjusted_balance_due;
        }

        $standaloneCredits = (float) $customer->creditDebitNotes
            ->filter(fn ($n) => $n->invoice_id === null
                && in_array($n->note_type, ['CREDIT_NOTE', 'CREDIT'], true)
                && strtoupper((string) $n->status) !== 'CANCELLED')
            ->sum('total_amount');

        $standaloneDebits = (float) $customer->creditDebitNotes
            ->filter(fn ($n) => $n->invoice_id === null
                && in_array($n->note_type, ['DEBIT_NOTE', 'DEBIT'], true)
                && strtoupper((string) $n->status) !== 'CANCELLED')
            ->sum('total_amount');

        $grossDue = $totalInvoiceDue + $standaloneDebits;
        $totalDeductions = $unadjustedAdvances + $standaloneCredits;

        return max(0.00, round($grossDue - $totalDeductions, 2));
    }

    /**
     * Compute tenant-wide live outstanding balance across all customers,
     * matching computeReadOnlyNetOutstanding() without relying on stale cached columns.
     */
    protected function computeTenantTotalOutstanding(): float
    {
        $customersMeta = Customer::query()->get(['id', 'outstanding_amount']);
        if ($customersMeta->isEmpty()) {
            return 0.0;
        }

        $invoiceNoteAdjustments = CreditDebitNote::query()
            ->whereNotNull('invoice_id')
            ->whereRaw("UPPER(COALESCE(status, '')) != 'CANCELLED'")
            ->whereIn('note_type', ['CREDIT_NOTE', 'CREDIT', 'DEBIT_NOTE', 'DEBIT'])
            ->selectRaw("
                invoice_id,
                SUM(CASE WHEN note_type IN ('CREDIT_NOTE', 'CREDIT') THEN total_amount ELSE 0 END) AS credit_sum,
                SUM(CASE WHEN note_type IN ('DEBIT_NOTE', 'DEBIT') THEN total_amount ELSE 0 END) AS debit_sum
            ")
            ->groupBy('invoice_id')
            ->get()
            ->keyBy('invoice_id');

        $hasActivityCustomerIds = [];
        $invoiceDueByCustomer = [];
        foreach (Invoice::query()->get(['id', 'customer_id', 'total_amount', 'amount_received', 'status']) as $inv) {
            $hasActivityCustomerIds[$inv->customer_id] = true;
            if (strtoupper((string) $inv->status) === 'CANCELLED') {
                continue;
            }
            $adj = $invoiceNoteAdjustments->get($inv->id);
            $credits = (float) ($adj->credit_sum ?? 0);
            $debits = (float) ($adj->debit_sum ?? 0);
            $adjTotal = max(0.0, round((float) $inv->total_amount + $debits - $credits, 2));
            $adjDue = max(0.0, round($adjTotal - (float) $inv->amount_received, 2));
            $invoiceDueByCustomer[$inv->customer_id] = ($invoiceDueByCustomer[$inv->customer_id] ?? 0.0) + $adjDue;
        }

        $standaloneNotesByCustomer = CreditDebitNote::query()
            ->whereNull('invoice_id')
            ->selectRaw("
                customer_id,
                SUM(CASE WHEN UPPER(COALESCE(status, '')) != 'CANCELLED' AND note_type IN ('CREDIT_NOTE', 'CREDIT') THEN total_amount ELSE 0 END) AS credit_sum,
                SUM(CASE WHEN UPPER(COALESCE(status, '')) != 'CANCELLED' AND note_type IN ('DEBIT_NOTE', 'DEBIT') THEN total_amount ELSE 0 END) AS debit_sum
            ")
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        foreach ($standaloneNotesByCustomer->keys() as $cid) {
            $hasActivityCustomerIds[$cid] = true;
        }

        $advanceOffsetsByOrder = PaymentReceipt::query()
            ->whereNotNull('sales_order_id')
            ->where('payment_mode', 'ADVANCE_OFFSET')
            ->selectRaw('sales_order_id, SUM(amount_received) AS offset_sum')
            ->groupBy('sales_order_id')
            ->pluck('offset_sum', 'sales_order_id');

        $unadjustedAdvByCustomer = [];
        foreach (SalesOrder::query()->get(['id', 'customer_id', 'advance_received']) as $so) {
            $hasActivityCustomerIds[$so->customer_id] = true;
            $adv = (float) $so->advance_received;
            if ($adv > 0) {
                $alreadyAdjusted = (float) ($advanceOffsetsByOrder[$so->id] ?? 0);
                $unadjusted = max(0.0, $adv - $alreadyAdjusted);
                $unadjustedAdvByCustomer[$so->customer_id] = ($unadjustedAdvByCustomer[$so->customer_id] ?? 0.0) + $unadjusted;
            }
        }

        $totalOutstanding = 0.0;
        foreach ($customersMeta as $custMeta) {
            $cid = $custMeta->id;
            if (! isset($hasActivityCustomerIds[$cid])) {
                $totalOutstanding += max(0.0, round((float) $custMeta->outstanding_amount, 2));

                continue;
            }

            $invDue = $invoiceDueByCustomer[$cid] ?? 0.0;
            $noteRow = $standaloneNotesByCustomer->get($cid);
            $standaloneCredits = (float) ($noteRow->credit_sum ?? 0);
            $standaloneDebits = (float) ($noteRow->debit_sum ?? 0);
            $unadjustedAdv = round($unadjustedAdvByCustomer[$cid] ?? 0.0, 2);

            $grossDue = $invDue + $standaloneDebits;
            $totalDeductions = $unadjustedAdv + $standaloneCredits;
            $totalOutstanding += max(0.0, round($grossDue - $totalDeductions, 2));
        }

        return round($totalOutstanding, 2);
    }

    /**
     * Build card metrics for Customer Index listing (Sec 5.1).
     */
    protected function buildCustomerCardSummary(Customer $cust): array
    {
        $productSummary = $cust->product_fulfillment_summary;
        $orderedQty = round((float) $productSummary->sum('total_ordered'), 2);
        $suppliedQty = round((float) $productSummary->sum('total_shipped'), 2);
        $pendingQty = round((float) $productSummary->sum('total_pending'), 2);
        $fulfillPct = $orderedQty > 0 ? min(100.0, round(($suppliedQty / $orderedQty) * 100, 1)) : 100.0;

        $invoicedTotal = (float) $cust->invoices
            ->filter(fn ($inv) => strtoupper((string) $inv->status) !== 'CANCELLED')
            ->sum('total_amount');
        $totalRevenue = $invoicedTotal > 0 ? $invoicedTotal : (float) $cust->total_revenue;

        $totalPaid = round((float) $cust->paymentReceipts
            ->filter(fn ($r) => strtoupper((string) $r->payment_mode) !== 'ADVANCE_OFFSET')
            ->sum('amount_received'), 2);

        $unadjustedAdv = $this->computeUnadjustedAdvances($cust);
        $outstanding = $this->computeReadOnlyNetOutstanding($cust, $unadjustedAdv);

        $activeInvoices = $cust->invoices
            ->filter(fn ($inv) => strtoupper((string) $inv->status) !== 'CANCELLED');

        $overdueInvoices = $activeInvoices->filter(
            fn ($inv) => $inv->adjusted_balance_due > 0 && $inv->due_date && $inv->due_date->isPast()
        );
        $overdueAmount = round((float) $overdueInvoices->sum('adjusted_balance_due'), 2);
        $overdueCount = $overdueInvoices->count();

        $nextDueInvoice = $activeInvoices
            ->filter(fn ($inv) => $inv->adjusted_balance_due > 0 && $inv->due_date !== null)
            ->sortBy(fn ($inv) => $inv->due_date->timestamp)
            ->first();

        $lastInvoice = $activeInvoices
            ->sortByDesc(fn ($inv) => sprintf('%012d-%010d', $inv->invoice_date?->timestamp ?? 0, $inv->id))
            ->first();

        $pendingPaymentFollowups = $cust->followups
            ->where('status', 'PENDING')
            ->where('type', 'PAYMENT_FOLLOWUP')
            ->count();

        return [
            'ordered_qty' => $orderedQty,
            'supplied_qty' => $suppliedQty,
            'pending_qty' => $pendingQty,
            'fulfillment_pct' => $fulfillPct,
            'product_summary' => $productSummary,
            'total_revenue' => $totalRevenue,
            'total_invoiced' => $invoicedTotal,
            'total_paid' => $totalPaid,
            'outstanding' => $outstanding,
            'overdue_amount' => $overdueAmount,
            'overdue_count' => $overdueCount,
            'next_due_invoice' => $nextDueInvoice,
            'last_invoice' => $lastInvoice,
            'pending_payment_followups' => $pendingPaymentFollowups,
            'pending_actions_count' => $cust->followups->where('status', 'PENDING')->count(),
        ];
    }

    /**
     * Resolve analytics date range filter for Customer Show.
     */
    protected function resolveAnalyticsDateFilter(Customer $customer, Request $request): array
    {
        $range = (string) $request->input('range', '12m');
        $now = Carbon::now();

        $start = null;
        $end = $now->copy()->endOfDay();

        if ($range === 'custom' && $request->filled('from') && $request->filled('to')) {
            try {
                $start = Carbon::parse($request->input('from'))->startOfDay();
                $end = Carbon::parse($request->input('to'))->endOfDay();
                if ($start->gt($end)) {
                    [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
                }
            } catch (\Throwable $e) {
                $range = '12m';
            }
        }

        if ($start === null) {
            if ($range === '6m') {
                $start = $now->copy()->subMonths(5)->startOfMonth();
            } elseif ($range === 'fy') {
                $fyStartYear = $now->month >= 4 ? $now->year : $now->year - 1;
                $start = Carbon::create($fyStartYear, 4, 1)->startOfDay();
                $end = Carbon::create($fyStartYear + 1, 3, 31)->endOfDay();
            } elseif ($range === 'all') {
                $earliestOrder = $customer->salesOrders->min('order_date');
                $earliestInv = $customer->invoices->min('invoice_date');
                $candidates = array_filter([$earliestOrder, $earliestInv]);
                if (! empty($candidates)) {
                    $minDate = collect($candidates)->map(fn ($d) => Carbon::parse($d))->sort()->first();
                    $start = $minDate->copy()->startOfMonth();
                } else {
                    $start = $now->copy()->subMonths(11)->startOfMonth();
                }
            } else {
                $range = '12m';
                $start = $now->copy()->subMonths(11)->startOfMonth();
            }
        }

        $monthsCount = max(1, (int) round($start->diffInDays($end) / 30.4375));
        if ($start->format('Y-m') === $end->format('Y-m')) {
            $monthsCount = 1;
        } else {
            $monthsCount = max(1, ($end->year - $start->year) * 12 + ($end->month - $start->month) + 1);
        }

        return [
            'range' => $range,
            'from' => $start->format('Y-m-d'),
            'to' => $end->format('Y-m-d'),
            'start' => $start,
            'end' => $end,
            'months_count' => $monthsCount,
            'label' => $start->format('d M Y').' – '.$end->format('d M Y'),
        ];
    }

    /**
     * Resolve supplied quantity from non-cancelled shipment items, falling back to SalesOrderItem::shipped_qty.
     */
    protected function resolveOrderItemSuppliedQty($item): float
    {
        if ($item->relationLoaded('shipmentItems')) {
            $activeShipmentItems = $item->shipmentItems->filter(function ($si) {
                return strtoupper((string) ($si->shipment?->status ?? '')) !== 'CANCELLED';
            });

            if ($activeShipmentItems->isNotEmpty()) {
                return (float) $activeShipmentItems->sum('quantity');
            }
        }

        return (float) ($item->shipped_qty ?? 0);
    }

    /**
     * Build Product-wise Demand Insights strictly from confirmed non-cancelled orders (Sec 5.3).
     */
    protected function buildDemandInsights(Customer $customer, array $dateFilter): array
    {
        $start = $dateFilter['start'];
        $end = $dateFilter['end'];
        $monthsCount = max(1, (int) $dateFilter['months_count']);

        $confirmedOrders = $customer->salesOrders->filter(function ($so) use ($start, $end) {
            if (in_array(strtoupper((string) $so->status), ['CANCELLED', 'REJECTED', 'DRAFT'], true)) {
                return false;
            }
            $orderDate = $so->order_date ? Carbon::parse($so->order_date) : $so->created_at;

            return $orderDate && $orderDate->between($start, $end);
        });

        $byProduct = [];

        foreach ($confirmedOrders as $so) {
            $orderDate = $so->order_date ? Carbon::parse($so->order_date) : $so->created_at;
            foreach ($so->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $pid = $item->product_id;
                $product = $item->product;
                $ordered = (float) $item->order_qty;
                $supplied = $this->resolveOrderItemSuppliedQty($item);

                if (! isset($byProduct[$pid])) {
                    $byProduct[$pid] = [
                        'product_id' => $pid,
                        'product_name' => $product?->product_name ?? "Product #{$pid}",
                        'product_code' => $product?->product_code ?? '',
                        'uom' => $product?->uom ?: 'KG',
                        'total_ordered' => 0.0,
                        'total_supplied' => 0.0,
                        'remaining_qty' => 0.0,
                        'orders_count' => 0,
                        'order_ids' => [],
                        'latest_confirmed_order_date' => $orderDate,
                    ];
                }

                $byProduct[$pid]['total_ordered'] += $ordered;
                $byProduct[$pid]['total_supplied'] += $supplied;

                if (! in_array($so->id, $byProduct[$pid]['order_ids'], true)) {
                    $byProduct[$pid]['order_ids'][] = $so->id;
                    $byProduct[$pid]['orders_count']++;
                }

                if ($orderDate && (! $byProduct[$pid]['latest_confirmed_order_date'] || $orderDate->gt($byProduct[$pid]['latest_confirmed_order_date']))) {
                    $byProduct[$pid]['latest_confirmed_order_date'] = $orderDate;
                }
            }
        }

        $items = collect(array_values($byProduct))->map(function (array $row) use ($monthsCount) {
            $totalOrdered = round($row['total_ordered'], 2);
            $totalSupplied = round($row['total_supplied'], 2);
            $remaining = max(0.0, round($totalOrdered - $totalSupplied, 2));
            $avgMonthly = round($totalOrdered / $monthsCount, 2);
            $estimatedYearly = round($avgMonthly * 12, 2);

            return (object) [
                'product_id' => $row['product_id'],
                'product_name' => $row['product_name'],
                'product_code' => $row['product_code'],
                'uom' => $row['uom'],
                'total_ordered' => $totalOrdered,
                'total_supplied' => $totalSupplied,
                'remaining_qty' => $remaining,
                'avg_monthly_ordered' => $avgMonthly,
                'estimated_yearly_requirement' => $estimatedYearly,
                'orders_count' => $row['orders_count'],
                'latest_confirmed_order_date' => $row['latest_confirmed_order_date'],
            ];
        })->sortByDesc('total_ordered')->values();

        return [
            'period_label' => $dateFilter['label'],
            'months_count' => $monthsCount,
            'items' => $items,
        ];
    }

    /**
     * Build Product-wise Profitability (Sec 5.4).
     * Never fabricates 100% profit when standard_cost <= 0 or missing.
     */
    protected function buildProfitabilityAnalysis(Customer $customer): Collection
    {
        $productsMap = [];

        // Gather from confirmed SalesOrders first (sorted newest to oldest so latest confirmed price wins)
        $confirmedOrders = $customer->salesOrders
            ->filter(fn ($so) => ! in_array(strtoupper((string) $so->status), ['CANCELLED', 'REJECTED', 'DRAFT'], true))
            ->sortByDesc(fn ($so) => sprintf('%012d-%010d', $so->order_date?->timestamp ?? 0, $so->id));

        foreach ($confirmedOrders as $so) {
            foreach ($so->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $pid = $item->product_id;
                if (! isset($productsMap[$pid])) {
                    $productsMap[$pid] = [
                        'product' => $item->product,
                        'selling_price' => (float) $item->rate,
                        'price_source' => "Confirmed Order {$so->order_number}",
                        'price_date' => $so->order_date,
                        'ordered_qty' => 0.0,
                        'invoiced_qty' => 0.0,
                    ];
                }
                $productsMap[$pid]['ordered_qty'] += (float) $item->order_qty;
            }
        }

        // Also include any products from invoices if not already present or if order had 0 rate
        $activeInvoices = $customer->invoices
            ->filter(fn ($inv) => strtoupper((string) $inv->status) !== 'CANCELLED')
            ->sortByDesc(fn ($inv) => sprintf('%012d-%010d', $inv->invoice_date?->timestamp ?? 0, $inv->id));

        foreach ($activeInvoices as $inv) {
            foreach ($inv->items as $item) {
                if (! $item->product_id) {
                    continue;
                }
                $pid = $item->product_id;
                if (! isset($productsMap[$pid])) {
                    $productsMap[$pid] = [
                        'product' => $item->product,
                        'selling_price' => (float) $item->rate,
                        'price_source' => "Tax Invoice {$inv->invoice_number}",
                        'price_date' => $inv->invoice_date,
                        'ordered_qty' => 0.0,
                        'invoiced_qty' => 0.0,
                    ];
                } elseif ($productsMap[$pid]['selling_price'] <= 0 && (float) $item->rate > 0) {
                    $productsMap[$pid]['selling_price'] = (float) $item->rate;
                    $productsMap[$pid]['price_source'] = "Tax Invoice {$inv->invoice_number}";
                    $productsMap[$pid]['price_date'] = $inv->invoice_date;
                }
                $productsMap[$pid]['invoiced_qty'] += (float) $item->quantity;
            }
        }

        return collect($productsMap)->map(function (array $entry, int $pid) {
            $product = $entry['product'];
            $sellingPrice = round((float) $entry['selling_price'], 2);
            $cost = $product && $product->standard_cost !== null ? round((float) $product->standard_cost, 2) : 0.0;
            $hasValidCost = $cost > 0.0;
            $hasValidPrice = $sellingPrice > 0.0;

            $grossProfit = null;
            $profitMarginPct = null;
            $profitRatio = null;

            if ($hasValidCost && $hasValidPrice) {
                $grossProfit = round($sellingPrice - $cost, 2);
                $profitMarginPct = round(($grossProfit / $sellingPrice) * 100, 2);
                $profitRatio = round($grossProfit / $sellingPrice, 4);
            }

            $referenceQty = $entry['ordered_qty'] > 0 ? $entry['ordered_qty'] : $entry['invoiced_qty'];

            return (object) [
                'product_id' => $pid,
                'product_name' => $product?->product_name ?? "Product #{$pid}",
                'product_code' => $product?->product_code ?? '',
                'uom' => $product?->uom ?: 'KG',
                'selling_price' => $sellingPrice,
                'price_source' => $entry['price_source'],
                'price_date' => $entry['price_date'],
                'standard_cost' => $cost,
                'cost_available' => $hasValidCost,
                'price_available' => $hasValidPrice,
                'gross_profit' => $grossProfit,
                'profit_margin_pct' => $profitMarginPct,
                'profit_ratio' => $profitRatio,
                'reference_qty' => round($referenceQty, 2),
                'estimated_total_profit' => ($grossProfit !== null && $referenceQty > 0)
                    ? round($grossProfit * $referenceQty, 2)
                    : null,
            ];
        })->values();
    }

    /**
     * Build Chart.js datasets strictly from database records within the selected date range (Sec 5.2).
     */
    protected function buildCustomerChartsData(Customer $customer, array $dateFilter): array
    {
        $start = $dateFilter['start']->copy()->startOfMonth();
        $end = $dateFilter['end']->copy()->endOfMonth();

        // Build month buckets between start and end (cap at 36 months if very wide range)
        $monthBuckets = [];
        $cursor = $start->copy();
        $safety = 0;
        while ($cursor->lte($end) && $safety < 60) {
            $key = $cursor->format('Y-m');
            $monthBuckets[$key] = [
                'label' => $cursor->format('M Y'),
                'sales' => 0.0,
                'ordered_qty' => 0.0,
                'supplied_qty' => 0.0,
                'billed' => 0.0,
                'collected' => 0.0,
                'outstanding_end' => 0.0,
            ];
            $cursor->addMonth();
            $safety++;
        }

        // 1. Invoices (Monthly Sales & Billed) + Yearly Sales (Indian FY)
        $fySales = [];
        $activeInvoices = $customer->invoices->filter(fn ($inv) => strtoupper((string) $inv->status) !== 'CANCELLED');

        foreach ($activeInvoices as $inv) {
            $invDate = $inv->invoice_date ? Carbon::parse($inv->invoice_date) : $inv->created_at;
            if (! $invDate) {
                continue;
            }

            $fyStartYear = $invDate->month >= 4 ? $invDate->year : $invDate->year - 1;
            $fyKey = 'FY '.$fyStartYear.'-'.substr((string) ($fyStartYear + 1), 2);
            if (! isset($fySales[$fyKey])) {
                $fySales[$fyKey] = ['start_year' => $fyStartYear, 'label' => $fyKey, 'amount' => 0.0];
            }
            $fySales[$fyKey]['amount'] += (float) $inv->total_amount;

            $mKey = $invDate->format('Y-m');
            if (isset($monthBuckets[$mKey])) {
                $monthBuckets[$mKey]['sales'] += (float) $inv->total_amount;
                $monthBuckets[$mKey]['billed'] += (float) $inv->total_amount;
            }
        }

        // 2. Confirmed Orders & Shipments (Monthly Ordered vs Supplied Quantity + Product Mix)
        $productMix = [];
        $confirmedOrders = $customer->salesOrders->filter(
            fn ($so) => ! in_array(strtoupper((string) $so->status), ['CANCELLED', 'REJECTED', 'DRAFT'], true)
        );

        foreach ($confirmedOrders as $so) {
            $orderDate = $so->order_date ? Carbon::parse($so->order_date) : $so->created_at;
            if ($orderDate && $orderDate->between($dateFilter['start'], $dateFilter['end'])) {
                $mKey = $orderDate->format('Y-m');
                foreach ($so->items as $item) {
                    $qty = (float) $item->order_qty;
                    if (isset($monthBuckets[$mKey])) {
                        $monthBuckets[$mKey]['ordered_qty'] += $qty;
                    }

                    $pName = $item->product?->product_name ?? 'Other';
                    $productMix[$pName] = ($productMix[$pName] ?? 0.0) + $qty;
                }
            }

            foreach ($so->shipments as $shipment) {
                if (strtoupper((string) $shipment->status) === 'CANCELLED') {
                    continue;
                }
                $shipDate = $shipment->shipment_date ? Carbon::parse($shipment->shipment_date) : $shipment->created_at;
                if ($shipDate && $shipDate->between($dateFilter['start'], $dateFilter['end'])) {
                    $sKey = $shipDate->format('Y-m');
                    if (isset($monthBuckets[$sKey])) {
                        $monthBuckets[$sKey]['supplied_qty'] += (float) $shipment->items->sum('quantity');
                    }
                }
            }
        }

        // 3. Payment Receipts (Cash/Bank collections, excluding ADVANCE_OFFSET)
        foreach ($customer->paymentReceipts as $rcpt) {
            if (strtoupper((string) $rcpt->payment_mode) === 'ADVANCE_OFFSET') {
                continue;
            }
            $rDate = $rcpt->receipt_date ? Carbon::parse($rcpt->receipt_date) : $rcpt->created_at;
            if (! $rDate) {
                continue;
            }
            $mKey = $rDate->format('Y-m');
            if (isset($monthBuckets[$mKey])) {
                $monthBuckets[$mKey]['collected'] += (float) $rcpt->amount_received;
            }
        }

        // 4. Running Outstanding Payment Trend over window (opening before window + monthly net changes)
        $allLedger = $this->collectCustomerLedgerTransactions($customer);
        $runningBeforeWindow = 0.0;
        $monthlyNetChanges = [];

        foreach ($allLedger as $entry) {
            $dt = $entry['occurred_at'];
            if ($dt->lt($start)) {
                $runningBeforeWindow += ($entry['debit'] - $entry['credit']);
            } elseif ($dt->lte($end)) {
                $mKey = $dt->format('Y-m');
                $monthlyNetChanges[$mKey] = ($monthlyNetChanges[$mKey] ?? 0.0) + ($entry['debit'] - $entry['credit']);
            }
        }

        $runningBal = $runningBeforeWindow;
        foreach ($monthBuckets as $mKey => &$bucket) {
            $runningBal += ($monthlyNetChanges[$mKey] ?? 0.0);
            $bucket['outstanding_end'] = round(max(0.0, $runningBal), 2);
            $bucket['sales'] = round($bucket['sales'], 2);
            $bucket['ordered_qty'] = round($bucket['ordered_qty'], 2);
            $bucket['supplied_qty'] = round($bucket['supplied_qty'], 2);
            $bucket['billed'] = round($bucket['billed'], 2);
            $bucket['collected'] = round($bucket['collected'], 2);
        }
        unset($bucket);

        uasort($fySales, fn ($a, $b) => $a['start_year'] <=> $b['start_year']);
        arsort($productMix);
        $topProductMix = array_slice($productMix, 0, 8, true);

        return [
            'month_labels' => array_column($monthBuckets, 'label'),
            'monthly_sales' => array_column($monthBuckets, 'sales'),
            'monthly_ordered_qty' => array_column($monthBuckets, 'ordered_qty'),
            'monthly_supplied_qty' => array_column($monthBuckets, 'supplied_qty'),
            'monthly_billed' => array_column($monthBuckets, 'billed'),
            'monthly_collected' => array_column($monthBuckets, 'collected'),
            'monthly_outstanding' => array_column($monthBuckets, 'outstanding_end'),
            'yearly_labels' => array_values(array_column($fySales, 'label')),
            'yearly_sales' => array_values(array_map(fn ($r) => round($r['amount'], 2), $fySales)),
            'product_mix_labels' => array_keys($topProductMix),
            'product_mix_values' => array_values(array_map(fn ($v) => round($v, 2), $topProductMix)),
        ];
    }

    /**
     * Build Product-wise Reorder Opportunity Section data (Sec 5.5).
     */
    protected function buildReorderSectionData(Customer $customer, float $thresholdPct): array
    {
        $confirmedOrders = $customer->salesOrders->filter(
            fn ($so) => ! in_array(strtoupper((string) $so->status), ['CANCELLED', 'REJECTED', 'DRAFT'], true)
        );

        $perProduct = [];

        foreach ($confirmedOrders as $so) {
            $orderDate = $so->order_date ? Carbon::parse($so->order_date) : $so->created_at;
            $monthKey = $orderDate?->format('M Y') ?? 'Unknown';
            $yearKey = $orderDate?->format('Y') ?? 'Unknown';

            $itemsByProduct = $so->items->filter(fn ($it) => ! empty($it->product_id))->groupBy('product_id');

            foreach ($itemsByProduct as $pid => $items) {
                $firstItem = $items->last();
                $product = $firstItem->product;
                $ordered = round((float) $items->sum('order_qty'), 2);
                $supplied = round((float) $items->sum(fn ($it) => $this->resolveOrderItemSuppliedQty($it)), 2);
                $remaining = max(0.0, round($ordered - $supplied, 2));
                $pct = $ordered > 0 ? round(($supplied / $ordered) * 100, 1) : 0.0;

                if (! isset($perProduct[$pid])) {
                    $perProduct[$pid] = [
                        'product_id' => $pid,
                        'product_name' => $product?->product_name ?? "Product #{$pid}",
                        'product_code' => $product?->product_code ?? '',
                        'uom' => $product?->uom ?: 'KG',
                        'latest_rate' => (float) ($firstItem->rate ?? $product?->standard_rate ?? 0),
                        'total_ordered' => 0.0,
                        'total_supplied' => 0.0,
                        'total_remaining' => 0.0,
                        'open_orders' => [],
                        'monthly_history' => [],
                        'yearly_history' => [],
                    ];
                }

                $perProduct[$pid]['total_ordered'] += $ordered;
                $perProduct[$pid]['total_supplied'] += $supplied;
                $perProduct[$pid]['total_remaining'] += $remaining;

                if ($remaining > 0) {
                    $perProduct[$pid]['open_orders'][] = (object) [
                        'order_id' => $so->id,
                        'order_number' => $so->order_number,
                        'order_date' => $orderDate,
                        'ordered_qty' => $ordered,
                        'supplied_qty' => $supplied,
                        'remaining_qty' => $remaining,
                        'fulfillment_pct' => min(100.0, $pct),
                        'meets_threshold' => $pct >= $thresholdPct,
                        'rate' => (float) ($firstItem->rate ?? 0),
                    ];
                }

                if (! isset($perProduct[$pid]['monthly_history'][$monthKey])) {
                    $perProduct[$pid]['monthly_history'][$monthKey] = ['ordered' => 0.0, 'supplied' => 0.0];
                }
                $perProduct[$pid]['monthly_history'][$monthKey]['ordered'] += $ordered;
                $perProduct[$pid]['monthly_history'][$monthKey]['supplied'] += $supplied;

                if (! isset($perProduct[$pid]['yearly_history'][$yearKey])) {
                    $perProduct[$pid]['yearly_history'][$yearKey] = ['ordered' => 0.0, 'supplied' => 0.0];
                }
                $perProduct[$pid]['yearly_history'][$yearKey]['ordered'] += $ordered;
                $perProduct[$pid]['yearly_history'][$yearKey]['supplied'] += $supplied;
            }
        }

        $cards = collect(array_values($perProduct))->map(function (array $row) use ($customer, $thresholdPct) {
            $ordered = round($row['total_ordered'], 2);
            $supplied = round($row['total_supplied'], 2);
            $remaining = max(0.0, round($ordered - $supplied, 2));
            $pct = $ordered > 0 ? min(100.0, round(($supplied / $ordered) * 100, 1)) : 0.0;
            $hasOpenThreshold = collect($row['open_orders'])->contains(fn ($o) => $o->meets_threshold);

            $contactName = $customer->primary_contact_person ?: $customer->company_name;
            $uom = $row['uom'];
            $rateFmt = number_format($row['latest_rate'], 2);
            $remFmt = number_format($remaining, 0);

            $followupPrompt = $remaining > 0
                ? "Hi {$contactName}, we have dispatched ".number_format($supplied, 0)." {$uom} ({$pct}%) of your {$row['product_name']} commitment with {$remFmt} {$uom} remaining. Would you like us to lock your next PO at ₹{$rateFmt}/{$uom} so dispatch stays uninterrupted?"
                : "Hi {$contactName}, your previous {$row['product_name']} order (".number_format($ordered, 0)." {$uom}) is 100% fulfilled. Ready to schedule your next requirement at ₹{$rateFmt}/{$uom}?";

            return (object) [
                'product_id' => $row['product_id'],
                'product_name' => $row['product_name'],
                'product_code' => $row['product_code'],
                'uom' => $uom,
                'latest_rate' => $row['latest_rate'],
                'total_ordered' => $ordered,
                'total_supplied' => $supplied,
                'total_remaining' => $remaining,
                'fulfillment_pct' => $pct,
                'meets_threshold' => $hasOpenThreshold || ($remaining > 0 && $pct >= $thresholdPct),
                'open_orders' => collect($row['open_orders']),
                'monthly_history' => array_slice($row['monthly_history'], 0, 6, true),
                'yearly_history' => $row['yearly_history'],
                'followup_prompt' => $followupPrompt,
            ];
        })->sortByDesc('meets_threshold')->values();

        return [
            'cards' => $cards,
            'persisted_opportunities' => $customer->reorderOpportunities,
            'open_opportunities_count' => $customer->reorderOpportunities->where('status', 'OPEN')->count(),
        ];
    }

    /**
     * Collect all chronological AR ledger transactions for a customer.
     * Excludes cancelled invoices/notes and internal ADVANCE_OFFSET receipts to avoid double-counting.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function collectCustomerLedgerTransactions(Customer $customer): Collection
    {
        $customer->loadMissing([
            'invoices.salesOrder',
            'creditDebitNotes.invoice',
            'paymentReceipts.salesOrder',
            'paymentReceipts.invoice',
        ]);

        $entries = collect();

        // 1. Debits: Tax Invoices
        foreach ($customer->invoices as $inv) {
            if (strtoupper((string) $inv->status) === 'CANCELLED') {
                continue;
            }
            $dt = $inv->invoice_date ? Carbon::parse($inv->invoice_date) : $inv->created_at;
            $entries->push([
                'sort_ts' => $dt?->timestamp ?? 0,
                'sort_order' => 1,
                'id' => $inv->id,
                'occurred_at' => $dt ?? Carbon::now(),
                'date_display' => $dt ? $dt->format('d M Y') : '—',
                'entry_type' => 'INVOICE',
                'type_label' => 'Tax Invoice',
                'reference' => $inv->invoice_number,
                'linked_ref' => $inv->display_po_numbers !== 'Direct Invoice' ? 'PO: '.$inv->display_po_numbers : null,
                'particulars' => 'Sales Billing (Due '.($inv->due_date ? $inv->due_date->format('d M Y') : '—').')',
                'debit' => round((float) $inv->total_amount, 2),
                'credit' => 0.00,
                'url' => route('invoices.pdf', $inv),
                'url_label' => 'Tax Invoice PDF',
            ]);
        }

        // 2. Debits & Credits: Credit / Debit Notes (excl. CANCELLED)
        foreach ($customer->creditDebitNotes as $note) {
            if (strtoupper((string) $note->status) === 'CANCELLED') {
                continue;
            }
            $dt = $note->note_date ? Carbon::parse($note->note_date) : $note->created_at;
            $isCredit = $note->is_credit_note;
            $amount = round((float) $note->total_amount, 2);

            $entries->push([
                'sort_ts' => $dt?->timestamp ?? 0,
                'sort_order' => $isCredit ? 3 : 2,
                'id' => $note->id,
                'occurred_at' => $dt ?? Carbon::now(),
                'date_display' => $dt ? $dt->format('d M Y') : '—',
                'entry_type' => $isCredit ? 'CREDIT_NOTE' : 'DEBIT_NOTE',
                'type_label' => $isCredit ? 'Credit Note' : 'Debit Note',
                'reference' => $note->note_number,
                'linked_ref' => $note->invoice ? 'Inv: '.$note->invoice->invoice_number : ($note->original_invoice_number ? 'Inv: '.$note->original_invoice_number : null),
                'particulars' => $note->reason ?: ($isCredit ? 'Commercial Credit Adjustment' : 'Supplementary Debit Charge'),
                'debit' => $isCredit ? 0.00 : $amount,
                'credit' => $isCredit ? $amount : 0.00,
                'url' => route('credit-debit-notes.show', $note),
                'url_label' => 'View Note',
            ]);
        }

        // 3. Credits: Cash/Bank Payment Receipts (EXCLUDE ADVANCE_OFFSET internal adjustment rows!)
        foreach ($customer->paymentReceipts as $rcpt) {
            if (strtoupper((string) $rcpt->payment_mode) === 'ADVANCE_OFFSET') {
                continue;
            }
            $dt = $rcpt->receipt_date ? Carbon::parse($rcpt->receipt_date) : $rcpt->created_at;
            $linkedParts = array_filter([
                $rcpt->invoice ? 'Inv: '.$rcpt->invoice->invoice_number : null,
                $rcpt->salesOrder ? 'PO: '.$rcpt->salesOrder->order_number : null,
            ]);
            $modeLabel = strtoupper((string) ($rcpt->payment_mode ?: 'BANK'));
            $refLabel = $rcpt->reference_number ? " · Ref: {$rcpt->reference_number}" : '';

            $entries->push([
                'sort_ts' => $dt?->timestamp ?? 0,
                'sort_order' => 4,
                'id' => $rcpt->id,
                'occurred_at' => $dt ?? Carbon::now(),
                'date_display' => $dt ? $dt->format('d M Y') : '—',
                'entry_type' => 'PAYMENT_RECEIPT',
                'type_label' => str_replace('_', ' ', $rcpt->receipt_type ?: 'PAYMENT RECEIPT'),
                'reference' => $rcpt->receipt_number,
                'linked_ref' => ! empty($linkedParts) ? implode(' · ', $linkedParts) : null,
                'particulars' => "Payment Received via {$modeLabel}{$refLabel}".($rcpt->remarks ? " — {$rcpt->remarks}" : ''),
                'debit' => 0.00,
                'credit' => round((float) $rcpt->amount_received, 2),
                'url' => $rcpt->invoice ? route('invoices.pdf', $rcpt->invoice) : null,
                'url_label' => $rcpt->invoice ? 'Linked Invoice' : null,
            ]);
        }

        return $entries->sortBy([
            ['sort_ts', 'asc'],
            ['sort_order', 'asc'],
            ['id', 'asc'],
        ])->values();
    }

    /**
     * Build filtered Client Financial Ledger with Opening Balance, Running Balance, and Closing Balance (Sec 7).
     */
    protected function buildCustomerLedger(Customer $customer, Request $request): array
    {
        $period = (string) $request->input('period', 'monthly');
        if (! in_array($period, ['monthly', 'yearly', 'custom', 'all'], true)) {
            $period = 'monthly';
        }

        $now = Carbon::now();
        $monthInput = trim((string) $request->input('month', $now->format('Y-m')));
        $yearInput = (int) $request->input('year', $now->year);
        if ($yearInput < 2000 || $yearInput > 2100) {
            $yearInput = $now->year;
        }

        $startDate = null;
        $endDate = null;
        $periodLabel = 'All Time';

        if ($period === 'monthly') {
            if (preg_match('/^\d{4}-\d{2}$/', $monthInput)) {
                $dt = Carbon::createFromFormat('Y-m', $monthInput)->startOfMonth();
            } elseif (is_numeric($monthInput) && (int) $monthInput >= 1 && (int) $monthInput <= 12) {
                $dt = Carbon::create($yearInput, (int) $monthInput, 1)->startOfMonth();
                $monthInput = $dt->format('Y-m');
            } else {
                $dt = $now->copy()->startOfMonth();
                $monthInput = $dt->format('Y-m');
            }
            $startDate = $dt->copy()->startOfDay();
            $endDate = $dt->copy()->endOfMonth()->endOfDay();
            $periodLabel = $dt->format('F Y');
        } elseif ($period === 'yearly') {
            $startDate = Carbon::create($yearInput, 1, 1)->startOfDay();
            $endDate = Carbon::create($yearInput, 12, 31)->endOfDay();
            $periodLabel = "Year {$yearInput}";
        } elseif ($period === 'custom') {
            $fromRaw = $request->input('from');
            $toRaw = $request->input('to');
            try {
                $startDate = $fromRaw ? Carbon::parse($fromRaw)->startOfDay() : $now->copy()->startOfMonth();
                $endDate = $toRaw ? Carbon::parse($toRaw)->endOfDay() : $now->copy()->endOfDay();
                if ($startDate->gt($endDate)) {
                    [$startDate, $endDate] = [$endDate->copy()->startOfDay(), $startDate->copy()->endOfDay()];
                }
            } catch (\Throwable $e) {
                $startDate = $now->copy()->startOfMonth();
                $endDate = $now->copy()->endOfDay();
            }
            $periodLabel = $startDate->format('d M Y').' – '.$endDate->format('d M Y');
        }

        $allEntries = $this->collectCustomerLedgerTransactions($customer);

        $openingBalance = 0.00;
        $filtered = [];

        foreach ($allEntries as $entry) {
            $dt = $entry['occurred_at'];
            if ($startDate !== null && $dt->lt($startDate)) {
                $openingBalance += ($entry['debit'] - $entry['credit']);

                continue;
            }
            if ($endDate !== null && $dt->gt($endDate)) {
                continue;
            }
            $filtered[] = $entry;
        }

        $openingBalance = round($openingBalance, 2);
        $runningBalance = $openingBalance;
        $totalDebits = 0.00;
        $totalCredits = 0.00;

        foreach ($filtered as &$entry) {
            $totalDebits += $entry['debit'];
            $totalCredits += $entry['credit'];
            $runningBalance = round($runningBalance + $entry['debit'] - $entry['credit'], 2);
            $entry['running_balance'] = $runningBalance;
        }
        unset($entry);

        $totalDebits = round($totalDebits, 2);
        $totalCredits = round($totalCredits, 2);
        $closingBalance = round($runningBalance, 2);
        $unadjustedAdvances = $this->computeUnadjustedAdvances($customer);

        return [
            'period' => $period,
            'month' => $monthInput,
            'year' => $yearInput,
            'from' => $startDate?->format('Y-m-d') ?? '',
            'to' => $endDate?->format('Y-m-d') ?? '',
            'period_label' => $periodLabel,
            'opening_balance' => $openingBalance,
            'entries' => $filtered,
            'total_debits' => $totalDebits,
            'total_credits' => $totalCredits,
            'closing_balance' => $closingBalance,
            'unadjusted_advances' => $unadjustedAdvances,
        ];
    }
}
