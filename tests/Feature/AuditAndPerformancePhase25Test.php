<?php

use App\Exports\CustomersExport;
use App\Exports\InvoicesExport;
use App\Exports\ProductsExport;
use App\Exports\SalesOrdersExport;
use App\Models\ActivityLog;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lead;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DashboardAnalyticsService;
use App\Services\TenantManager;
use App\Services\TransporterTrackingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

function p25Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase 2.5 Tenant {$suffix}",
        'slug' => "phase25-{$suffix}-".uniqid(),
        'industry' => 'Agro Exports',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'is_active' => true,
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
    ]);
}

function p25User(Tenant $tenant, string $spatieRole): User
{
    $user = User::provision([
        'name' => "{$spatieRole} User",
        'email' => strtolower($spatieRole).'_p25_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => in_array($spatieRole, ['OWNER', 'ADMIN'], true) ? $spatieRole : 'STAFF',
        'is_active' => true,
    ]);
    $user->assignRole($spatieRole);

    return $user;
}

test('security headers middleware sets defensive browser headers on responses', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
});

test('json exception handler hides raw exception details when app debug is false', function () {
    Route::get('/_p25-test-exception', function () {
        throw new RuntimeException('SENSITIVE_DB_PASSWORD_LEAK_XYZ');
    })->middleware('web');

    config(['app.debug' => false]);
    $prodResp = $this->getJson('/_p25-test-exception');
    $prodResp->assertStatus(500);
    expect($prodResp->getContent())->not->toContain('SENSITIVE_DB_PASSWORD_LEAK_XYZ');

    config(['app.debug' => true]);
    $debugResp = $this->getJson('/_p25-test-exception');
    $debugResp->assertStatus(500);
    expect($debugResp->getContent())->toContain('SENSITIVE_DB_PASSWORD_LEAK_XYZ');
});

test('sanitizeExcelCell and Excel exports neutralize CSV and formula injection payloads', function () {
    expect(sanitizeExcelCell('=CMD|"/C calc"!A0'))->toBe("'=CMD|\"/C calc\"!A0");
    expect(sanitizeExcelCell('  +1+1'))->toBe("'  +1+1");
    expect(sanitizeExcelCell('@SUM(A1:A2)'))->toBe("'@SUM(A1:A2)");
    expect(sanitizeExcelCell('-100'))->toBe("'-100");
    expect(sanitizeExcelCell("\tHYPERLINK"))->toBe("'\tHYPERLINK");
    expect(sanitizeExcelCell('Acme Agro Foods'))->toBe('Acme Agro Foods');
    expect(sanitizeExcelCell(null))->toBeNull();

    $tenant = p25Tenant('excel');
    TenantManager::setTenant($tenant);

    $customer = Customer::create([
        'tenant_id' => $tenant->id,
        'customer_code' => 'C-901',
        'company_name' => '=HYPERLINK("http://evil.example","Click")',
        'primary_contact_person' => '+cmd|calc',
        'gst_number' => '@formula',
        'city' => 'Mahuva',
        'state' => 'Gujarat',
        'payment_terms_days' => 30,
    ]);

    $product = Product::create([
        'tenant_id' => $tenant->id,
        'product_code' => 'P-901',
        'product_name' => '=2+2',
        'standard_rate' => 250,
        'uom' => 'KG',
        'is_active' => true,
    ]);

    $order = SalesOrder::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'order_number' => '-SO-901',
        'po_number' => '-PO-EVIL',
        'order_date' => now()->toDateString(),
        'total_amount' => 1000,
        'status' => 'PENDING',
    ]);

    SalesOrderItem::create([
        'tenant_id' => $tenant->id,
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'order_qty' => 4,
        'shipped_qty' => 0,
        'balance_qty' => 4,
        'rate' => 250,
        'order_value' => 1000,
        'status' => 'PENDING',
    ]);

    $invoice = Invoice::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_order_id' => $order->id,
        'invoice_number' => 'INV-901',
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'subtotal' => 1000,
        'tax_amount' => 50,
        'total_amount' => 1050,
        'amount_received' => 0,
        'balance_due' => 1050,
        'status' => 'PENDING',
    ]);

    $customerRow = (new CustomersExport)->map($customer);
    $productRow = (new ProductsExport)->map($product);
    $salesOrdersExport = new SalesOrdersExport;
    $orderRows = $salesOrdersExport->query()->get()->map(fn ($item) => $salesOrdersExport->map($item))->all();
    $invoiceRow = (new InvoicesExport)->map($invoice->load(['customer', 'salesOrder']));

    expect($customerRow[1])->toStartWith("'=");
    expect($customerRow[2])->toStartWith("'@");
    expect($customerRow[3])->toStartWith("'+");
    expect($productRow[1])->toStartWith("'=");
    expect($orderRows)->toHaveCount(1);
    expect($orderRows[0][0])->toStartWith("'-");
    expect($orderRows[0][2])->toStartWith("'=");
    expect($orderRows[0][3])->toStartWith("'=");
    expect($invoiceRow[2])->toStartWith("'=");
});

test('product document zip download strips directory traversal sequences from entry names', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $tenant = p25Tenant('zip');
    $user = p25User($tenant, 'ADMIN');
    TenantManager::setTenant($tenant);

    $product = Product::create([
        'tenant_id' => $tenant->id,
        'product_code' => 'P-ZIP',
        'product_name' => 'Dehydrated Garlic',
        'standard_rate' => 200,
        'uom' => 'KG',
        'is_active' => true,
    ]);

    $storedPath = "tenants/{$tenant->id}/products/coa_safe.txt";
    Storage::disk('local')->put($storedPath, 'Safe COA payload');

    ProductDocument::create([
        'tenant_id' => $tenant->id,
        'product_id' => $product->id,
        'document_type' => ProductDocument::TYPE_COA,
        'title' => 'COA Malicious Name',
        'file_path' => $storedPath,
        'file_name' => '../../../etc/passwd\\..\\evil.php',
        'mime_type' => 'text/plain',
        'file_size' => 16,
        'version_number' => 1,
        'is_latest' => true,
        'created_by' => $user->id,
    ]);

    $response = $this->actingAs($user)->get(route('products.documents.download-all', ['productId' => $product->id]));
    $response->assertStatus(200);

    $zipPath = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();

    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $entries[] = $name;
        expect($name)->not->toContain('..');
        expect($name)->not->toContain('\\');
        expect($name)->toStartWith('COA/');
    }
    $zip->close();
    expect($entries)->toHaveCount(1);
});

test('transporter live tracking cache is isolated per tenant', function () {
    $tenantA = p25Tenant('trkA');
    $tenantB = p25Tenant('trkB');

    $lr = 'LR-998877';
    $transporter = 'Generic Road Carrier';
    $hash = md5(strtolower($transporter).'_'.$lr);

    Cache::put("transporter_live_track_{$tenantA->id}_{$hash}", [
        'success' => true,
        'mode' => 'LIVE_API',
        'current_status' => 'TENANT_A_SECRET_STATUS',
        'scans' => [],
    ], now()->addMinutes(10));

    TenantManager::setTenant($tenantB);
    $resultB = TransporterTrackingService::fetchLiveTrackingDetails($transporter, $lr);
    expect($resultB['current_status'])->not->toBe('TENANT_A_SECRET_STATUS');

    TenantManager::setTenant($tenantA);
    $resultA = TransporterTrackingService::fetchLiveTrackingDetails($transporter, $lr);
    expect($resultA['current_status'])->toBe('TENANT_A_SECRET_STATUS');
});

test('login and profile views render functional passkey authentication controls', function () {
    $loginResponse = $this->get('/login');
    $loginResponse->assertStatus(200);
    $loginResponse->assertSee('Sign in with Passkey');
    $loginResponse->assertSee(route('passkey.login-options'), false);
    $loginResponse->assertSee(route('passkey.login'), false);

    $tenant = p25Tenant('passkey');
    $user = p25User($tenant, 'ADMIN');

    $profileResponse = $this->actingAs($user)->get(route('profile'));
    $profileResponse->assertStatus(200);
    $profileResponse->assertSee('Passkeys (Passwordless Sign-In)');
    $profileResponse->assertSee('Register Passkey');
    $profileResponse->assertSee(route('passkey.registration-options'), false);
    $profileResponse->assertSee(route('passkey.store'), false);
});

test('pipeline convert blocks duplicates, omits fake gstin, and logActivity persists without next action', function () {
    $tenant = p25Tenant('pipe');
    $salesUser = p25User($tenant, 'SALES');
    TenantManager::setTenant($tenant);

    $lead = Lead::create([
        'tenant_id' => $tenant->id,
        'company_name' => 'Kutch Spice Traders',
        'contact_person' => 'Rohan Shah',
        'phone' => '9898989898',
        'email' => 'rohan@kutchspice.example',
        'stage' => 'NEGOTIATION',
        'estimated_value' => 150000,
    ]);

    // Convert without GSTIN -> must store null, never hardcoded fallback
    $first = $this->actingAs($salesUser)->postJson(route('pipeline.convert', $lead->id), []);
    $first->assertStatus(200)->assertJson(['success' => true]);

    $lead->refresh();
    expect($lead->converted_customer_id)->not->toBeNull();
    $customer = Customer::findOrFail($lead->converted_customer_id);
    expect($customer->gst_number)->toBeNull();

    // Duplicate conversion attempt -> blocked cleanly without extra Customer
    $beforeCount = Customer::where('tenant_id', $tenant->id)->count();
    $second = $this->actingAs($salesUser)->postJson(route('pipeline.convert', $lead->id), []);
    $second->assertStatus(422)->assertJson(['success' => false]);
    expect(Customer::where('tenant_id', $tenant->id)->count())->toBe($beforeCount);

    // Log activity without next_action -> still persists timestamped note + ActivityLog
    $logResp = $this->actingAs($salesUser)->post(route('pipeline.activity', $lead->id), [
        'notes' => 'Confirmed annual export volume requirement.',
    ]);
    $logResp->assertRedirect();
    $lead->refresh();
    expect($lead->notes)->toContain('Confirmed annual export volume requirement.');
    expect(ActivityLog::where('customer_id', $customer->id)->where('activity_type', 'NOTE')->count())->toBe(1);
});

test('task complete enforces validation rules before mutating state', function () {
    $tenant = p25Tenant('taskval');
    $salesUser = p25User($tenant, 'SALES');
    TenantManager::setTenant($tenant);

    $customer = Customer::create([
        'tenant_id' => $tenant->id,
        'customer_code' => 'C-TSK-1',
        'company_name' => 'Task Validation Co',
        'city' => 'Rajkot',
        'state' => 'Gujarat',
        'payment_terms_days' => 30,
    ]);

    $task = FollowupTask::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'type' => 'SALES_FOLLOWUP',
        'reason' => 'Follow up on quote',
        'next_action' => 'Call buyer',
        'priority' => 'HIGH',
        'due_date' => now()->addDay(),
        'status' => 'PENDING',
    ]);

    $invalid = $this->actingAs($salesUser)->postJson(route('tasks.complete', $task->id), [
        'next_due_date' => 'not-a-date',
        'priority' => 'SUPER_CRITICAL',
    ]);
    $invalid->assertStatus(422);

    $valid = $this->actingAs($salesUser)->postJson(route('tasks.complete', $task->id), [
        'outcome_notes' => 'Buyer approved specs',
        'needs_next_action' => false,
    ]);
    $valid->assertStatus(200)->assertJson(['success' => true]);
    expect($task->fresh()->status)->toBe('COMPLETED');
});

test('dashboard analytics matches credit/debit adjusted KPIs, writes zero DB mutations on GET, and busts cache on invoice changes', function () {
    $tenant = p25Tenant('dashperf');
    $admin = p25User($tenant, 'ADMIN');
    TenantManager::setTenant($tenant);

    $customer = Customer::create([
        'tenant_id' => $tenant->id,
        'customer_code' => 'C-PERF-1',
        'company_name' => 'Saurashtra Foods Pvt Ltd',
        'city' => 'Mahuva',
        'state' => 'Gujarat',
        'payment_terms_days' => 30,
    ]);

    $product = Product::create([
        'tenant_id' => $tenant->id,
        'product_code' => 'P-PERF-1',
        'product_name' => 'Pink Onion Flakes',
        'standard_rate' => 200,
        'uom' => 'KG',
        'is_active' => true,
    ]);

    $order = SalesOrder::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'order_number' => 'SO-PERF-1',
        'po_number' => 'PO-PERF-1',
        'order_date' => now()->toDateString(),
        'total_amount' => 10000,
        'status' => 'CONFIRMED',
    ]);

    $overdueInv = Invoice::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'sales_order_id' => $order->id,
        'invoice_number' => 'INV-PERF-1',
        'invoice_date' => now()->subDays(45)->toDateString(),
        'due_date' => now()->subDays(10)->toDateString(),
        'subtotal' => 10000,
        'tax_amount' => 0,
        'total_amount' => 10000,
        'amount_received' => 2000,
        'balance_due' => 8000,
        'status' => 'PARTIAL',
    ]);

    InvoiceItem::create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $overdueInv->id,
        'product_id' => $product->id,
        'sales_order_id' => $order->id,
        'quantity' => 50,
        'rate' => 200,
        'amount' => 10000,
    ]);

    PaymentReceipt::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'invoice_id' => $overdueInv->id,
        'receipt_number' => 'RCP-PERF-1',
        'receipt_date' => now()->toDateString(),
        'amount_received' => 2000,
        'payment_mode' => 'NEFT',
    ]);

    // Active credit note of 1500 reduces balance from 8000 to 6500
    CreditDebitNote::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'invoice_id' => $overdueInv->id,
        'note_type' => CreditDebitNote::TYPE_CREDIT,
        'note_number' => 'CN-PERF-1',
        'note_date' => now()->toDateString(),
        'reason' => 'Moisture variance',
        'subtotal' => 1500,
        'tax_amount' => 0,
        'total_amount' => 1500,
        'status' => CreditDebitNote::STATUS_ISSUED,
    ]);

    // Cancelled credit note must be ignored in AR math
    CreditDebitNote::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'invoice_id' => $overdueInv->id,
        'note_type' => CreditDebitNote::TYPE_CREDIT,
        'note_number' => 'CN-PERF-CANC',
        'note_date' => now()->toDateString(),
        'reason' => 'Draft voided',
        'subtotal' => 3000,
        'tax_amount' => 0,
        'total_amount' => 3000,
        'status' => CreditDebitNote::STATUS_CANCELLED,
    ]);

    $customer->recalculateOutstandingAmount();
    expect((float) $customer->fresh()->outstanding_amount)->toBe(6500.0);

    // Measure GET / write count + verify analytics accuracy
    $writes = 0;
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) && ! str_contains($query->sql, 'sessions')) {
            $writes++;
        }
    });

    $resp = $this->actingAs($admin)->get(route('dashboard'));
    $resp->assertStatus(200);
    expect($writes)->toBe(0);
    expect(Cache::has(DashboardAnalyticsService::cacheKey($tenant->id)))->toBeTrue();

    $cached = Cache::get(DashboardAnalyticsService::cacheKey($tenant->id));
    expect((float) $cached['kpis']['all_time_sales'])->toBe(10000.0);
    expect((float) $cached['kpis']['outstanding_ar'])->toBe(6500.0);
    expect((float) $cached['kpis']['overdue_ar'])->toBe(6500.0);
    expect((float) $cached['receivables_aging']['total_outstanding'])->toBe(6500.0);

    // GET /customers/{id} must also perform 0 DB writes when outstanding is already reconciled
    $custWrites = 0;
    DB::listen(function ($query) use (&$custWrites) {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) && ! str_contains($query->sql, 'sessions')) {
            $custWrites++;
        }
    });
    $this->actingAs($admin)->get(route('customers.show', $customer->id))->assertStatus(200);
    expect($custWrites)->toBe(0);

    // Mutating via InvoiceController::store must invalidate dashboard cache
    $order2 = SalesOrder::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $customer->id,
        'order_number' => 'SO-PERF-2',
        'po_number' => 'PO-PERF-2',
        'order_date' => now()->toDateString(),
        'total_amount' => 5000,
        'status' => 'CONFIRMED',
    ]);
    $orderItem = SalesOrderItem::create([
        'tenant_id' => $tenant->id,
        'sales_order_id' => $order2->id,
        'product_id' => $product->id,
        'order_qty' => 10,
        'shipped_qty' => 10,
        'balance_qty' => 0,
        'rate' => 500,
        'order_value' => 5000,
        'status' => 'DISPATCHED',
    ]);
    $shipment = CommercialShipment::create([
        'tenant_id' => $tenant->id,
        'sales_order_id' => $order2->id,
        'shipment_number' => 'SHP-PERF-2',
        'shipment_date' => now()->toDateString(),
        'transporter' => 'V-Trans',
        'lr_number' => 'LR-PERF-2',
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ]);
    $shipmentItem = CommercialShipmentItem::create([
        'tenant_id' => $tenant->id,
        'commercial_shipment_id' => $shipment->id,
        'sales_order_item_id' => $orderItem->id,
        'quantity' => 10,
        'unit_value' => 500,
        'total_value' => 5000,
    ]);

    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $invStore = $this->actingAs($admin)->from(route('invoices.index'))->post(route('invoices.store'), [
        'customer_id' => $customer->id,
        'sales_order_id' => $order2->id,
        'commercial_shipment_id' => $shipment->id,
        'invoice_number' => 'INV-PERF-2',
        'invoice_date' => now()->toDateString(),
        'gst_rate' => 5,
        'selected_items' => [
            [
                'commercial_shipment_item_id' => $shipmentItem->id,
                'quantity' => 10,
                'rate' => 500,
                'amount' => 5000,
            ],
        ],
    ]);
    $invStore->assertRedirect(route('invoices.index'))->assertSessionHas('success');
    expect(Cache::has(DashboardAnalyticsService::cacheKey($tenant->id)))->toBeFalse();
});

test('six-role RBAC permission matrix enforces allow and 403 boundaries consistently', function () {
    $tenant = p25Tenant('rbac');
    TenantManager::setTenant($tenant);

    $owner = p25User($tenant, 'OWNER');
    $admin = p25User($tenant, 'ADMIN');
    $sales = p25User($tenant, 'SALES');
    $dispatch = p25User($tenant, 'DISPATCH');
    $accounts = p25User($tenant, 'ACCOUNTS');
    $viewer = p25User($tenant, 'VIEWER');

    // Dashboard & Customer read access: all 6 roles allowed
    foreach ([$owner, $admin, $sales, $dispatch, $accounts, $viewer] as $u) {
        $this->actingAs($u)->get(route('dashboard'))->assertStatus(200);
        $this->actingAs($u)->get(route('customers.index'))->assertStatus(200);
    }

    // VIEWER blocked from every state-changing & sensitive endpoint
    $this->actingAs($viewer)->post(route('customers.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('tasks.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('dashboard.generate-actions'), [])->assertStatus(403);
    $this->actingAs($viewer)->get(route('excel.index'))->assertStatus(403);
    $this->actingAs($viewer)->get(route('organization.settings'))->assertStatus(403);

    // SALES: denied dispatch shipments, accounts invoices, org settings, admin deletes
    $this->actingAs($sales)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($sales)->get(route('organization.settings'))->assertStatus(403);
    $this->actingAs($sales)->post(route('orders.destroy', 999999), [])->assertStatus(403);

    // DISPATCH: denied CRM pipeline, accounts invoices, org settings, admin deletes
    $this->actingAs($dispatch)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->get(route('organization.settings'))->assertStatus(403);
    $this->actingAs($dispatch)->post(route('shipments.destroy', 999999), [])->assertStatus(403);

    // ACCOUNTS: denied CRM pipeline, dispatch shipments, org settings, admin deletes; allowed Excel index
    $this->actingAs($accounts)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->get(route('organization.settings'))->assertStatus(403);
    $this->actingAs($accounts)->post(route('invoices.destroy', 999999), [])->assertStatus(403);
    $this->actingAs($accounts)->get(route('excel.index'))->assertStatus(200);

    // OWNER & ADMIN: allowed org settings and excel
    $this->actingAs($owner)->get(route('organization.settings'))->assertStatus(200);
    $this->actingAs($admin)->get(route('organization.settings'))->assertStatus(200);
});
