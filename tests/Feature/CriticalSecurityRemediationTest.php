<?php

use App\Models\AiInsight;
use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\Contact;
use App\Models\CourierShipment;
use App\Models\Customer;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    TenantManager::clear();
    Storage::fake('local');
    Storage::fake('public');
    Config::set('filesystems.default', 'local');
    Config::set('filesystems.disks.b2.key', null);
});

afterEach(function () {
    TenantManager::clear();
});

function createSecurityTenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Security Remediation Corp {$suffix}",
        'slug' => "sec-remed-{$suffix}-".rand(1000, 9999),
        'industry' => 'Dehydrated Foods',
        'plan' => 'Enterprise',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'is_active' => true,
    ]);
}

function createSecurityUser(
    Tenant $tenant,
    string $spatieRole,
    string $emailPrefix,
    ?string $legacyRoleColumn = null,
    bool $isActive = true
): User {
    Role::firstOrCreate(['name' => $spatieRole, 'guard_name' => 'web']);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'name' => "{$emailPrefix} ({$spatieRole})",
        'email' => "{$emailPrefix}_".uniqid('', true).'@example.com',
        'role' => $legacyRoleColumn ?? $spatieRole,
        'is_active' => $isActive,
    ]);

    $user->syncRoles([$spatieRole]);
    $tenant->users()->syncWithoutDetaching([
        $user->id => [
            'role' => $spatieRole,
            'is_default' => true,
        ],
    ]);

    return $user;
}

function createTenantCustomerAndProduct(Tenant $tenant, string $tag): array
{
    return TenantManager::runAsTenant($tenant, function () use ($tenant, $tag) {
        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-'.strtoupper($tag).'-'.rand(100, 999),
            'company_name' => "Client {$tag} Foods Pvt Ltd",
            'city' => 'Mahuva',
            'state' => 'Gujarat',
            'payment_terms_days' => 30,
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'product_code' => 'PRD-'.strtoupper($tag).'-'.rand(100, 999),
            'product_name' => "Dehydrated Onion {$tag}",
            'standard_rate' => 150,
            'hsn_code' => '07122000',
            'is_active' => true,
        ]);

        return [$customer, $product];
    });
}

// ============================================================================
// AREA A: Private File Storage & Authenticated Streaming
// ============================================================================

test('area A: unauthenticated users cannot access document, product document, or LR preview routes', function () {
    $tenant = createSecurityTenant('a-unauth');
    [$customer, $product] = createTenantCustomerAndProduct($tenant, 'A1');

    [$doc, $prodDoc, $shipment] = TenantManager::runAsTenant($tenant, function () use ($tenant, $customer, $product) {
        $doc = BusinessDocument::create([
            'tenant_id' => $tenant->id,
            'document_type' => 'PO',
            'document_number' => 'PO-UNAUTH-001',
            'customer_id' => $customer->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);

        $prodDoc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'Secret_COA.pdf',
            'file_path' => "product_documents/{$product->id}/secret_coa.pdf",
            'file_size' => 128,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'shipment_number' => 'SHP-UNAUTH-001',
            'shipment_date' => now(),
            'transporter' => 'Om Logistics',
            'lr_number' => 'LR-UNAUTH-001',
            'status' => 'DISPATCHED',
            'proof_document_url' => "documents/{$tenant->id}/lr_secret.pdf",
        ]);

        return [$doc, $prodDoc, $shipment];
    });

    TenantManager::clear();

    $this->get(route('documents.show', $doc->id))->assertRedirect(route('login'));
    $this->get(route('documents.preview', $doc->id))->assertRedirect(route('login'));
    $this->get(route('documents.download', $doc->id))->assertRedirect(route('login'));
    $this->get(route('products.documents.preview', ['productId' => $product->id, 'docId' => $prodDoc->id]))->assertRedirect(route('login'));
    $this->get(route('products.documents.download', ['productId' => $product->id, 'docId' => $prodDoc->id]))->assertRedirect(route('login'));
    $this->get(route('shipments.lr-preview', $shipment->id))->assertRedirect(route('login'));
});

test('area A: uploaded PO, Invoice, LR, and Product Documents store on private local disk and never on public disk', function () {
    $tenant = createSecurityTenant('a-priv');
    $user = createSecurityUser($tenant, 'ADMIN', 'admin_priv');
    [$customer, $product] = createTenantCustomerAndProduct($tenant, 'PRIV');

    // 1. PO upload via orders.store
    $poFile = UploadedFile::fake()->create('customer_po_priv.pdf', 200, 'application/pdf');
    $this->actingAs($user)->post(route('orders.store'), [
        'customer_id' => $customer->id,
        'po_number' => 'PO-PRIV-1001',
        'order_date' => now()->toDateString(),
        'po_document' => $poFile,
        'items' => [
            ['product_id' => $product->id, 'order_qty' => 500, 'rate' => 150],
        ],
    ])->assertRedirect(route('orders.index'));

    [$order, $orderItem, $poDoc] = TenantManager::runAsTenant($tenant, function () {
        $order = SalesOrder::where('po_number', 'PO-PRIV-1001')->firstOrFail();

        return [$order, $order->items()->firstOrFail(), $order->poDocument];
    });
    expect($poDoc)->not->toBeNull();
    Storage::disk('local')->assertExists($poDoc->activeVersion->file_path);
    Storage::disk('public')->assertMissing($poDoc->activeVersion->file_path);

    // 2. LR upload via shipments.store
    $lrFile = UploadedFile::fake()->create('bilty_priv.pdf', 180, 'application/pdf');
    $this->actingAs($user)->post(route('shipments.store'), [
        'transporter' => 'ACPL Cargo',
        'lr_number' => 'LR-PRIV-2001',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
        'lr_document' => $lrFile,
        'items' => [
            ['sales_order_item_id' => $orderItem->id, 'quantity' => 250],
        ],
    ])->assertRedirect(route('shipments.index'));

    [$shipment, $lrDoc] = TenantManager::runAsTenant($tenant, function () {
        $shipment = CommercialShipment::where('lr_number', 'LR-PRIV-2001')->firstOrFail();

        return [$shipment, $shipment->lrDocument];
    });
    expect($lrDoc)->not->toBeNull();
    Storage::disk('local')->assertExists($lrDoc->activeVersion->file_path);
    Storage::disk('public')->assertMissing($lrDoc->activeVersion->file_path);

    // 3. Invoice supporting doc + generated PDF via invoices.store
    $invFile = UploadedFile::fake()->create('eway_bill_priv.pdf', 150, 'application/pdf');
    $this->actingAs($user)->post(route('invoices.store'), [
        'customer_id' => $customer->id,
        'sales_order_id' => $order->id,
        'invoice_number' => 'INV-PRIV-3001',
        'invoice_date' => now()->toDateString(),
        'material_subtotal' => 37500,
        'freight_amount' => 0,
        'gst_rate' => 5,
        'invoice_document' => $invFile,
    ])->assertRedirect(route('invoices.index'));

    $invoice = TenantManager::runAsTenant($tenant, fn () => Invoice::where('invoice_number', 'INV-PRIV-3001')->firstOrFail());
    $invDocs = TenantManager::runAsTenant($tenant, fn () => BusinessDocument::where('invoice_id', $invoice->id)->with('activeVersion')->get());
    expect($invDocs->count())->toBeGreaterThanOrEqual(2);
    foreach ($invDocs as $d) {
        Storage::disk('local')->assertExists($d->activeVersion->file_path);
        Storage::disk('public')->assertMissing($d->activeVersion->file_path);
    }

    // 4. Product document & photo upload + authenticated URL verification
    $coaFile = UploadedFile::fake()->create('coa_priv.pdf', 120, 'application/pdf');
    $photoFile = UploadedFile::fake()->image('onion_priv.jpg', 400, 400);

    $this->actingAs($user)->postJson(route('products.documents.upload', $product->id), [
        'document' => $coaFile,
        'document_type' => 'coa',
        'file_name' => 'Private COA',
    ])->assertOk();

    $this->actingAs($user)->postJson(route('products.photos.upload', $product->id), [
        'photos' => [$photoFile],
    ])->assertOk();

    $prodDocs = TenantManager::runAsTenant($tenant, fn () => ProductDocument::where('product_id', $product->id)->get());
    expect($prodDocs)->toHaveCount(2);
    foreach ($prodDocs as $pd) {
        Storage::disk('local')->assertExists($pd->file_path);
        Storage::disk('public')->assertMissing($pd->file_path);
        expect($pd->file_url)->toBe(route('products.documents.preview', ['productId' => $product->id, 'docId' => $pd->id]));
        expect($pd->file_url)->not->toContain('/storage/');
    }

    // 5. Authorized preview & download work on private files with proper headers
    $docPreview = $this->actingAs($user)->get(route('documents.preview', $poDoc->id))->assertOk();
    $docPreview->assertHeader('Content-Type', 'application/pdf');
    expect($docPreview->headers->get('Content-Disposition'))->toContain('inline');

    $docDownload = $this->actingAs($user)->get(route('documents.download', $poDoc->id))->assertOk();
    expect($docDownload->headers->get('Content-Type'))->not->toBeEmpty();
    expect($docDownload->headers->get('Content-Disposition'))->toContain('attachment');

    $lrPreview = $this->actingAs($user)->get(route('shipments.lr-preview', $shipment->id))->assertOk();
    expect($lrPreview->headers->get('Content-Type'))->not->toBeEmpty();
    expect($lrPreview->headers->get('Content-Disposition'))->toContain('inline');

    $coaDoc = $prodDocs->firstWhere('document_type', ProductDocument::TYPE_COA);
    expect($coaDoc)->not->toBeNull();
    $prodPreview = $this->actingAs($user)->get(route('products.documents.preview', ['productId' => $product->id, 'docId' => $coaDoc->id]))->assertOk();
    $prodPreview->assertHeader('Content-Type', 'application/pdf');
    expect($prodPreview->headers->get('Content-Disposition'))->toContain('inline');

    $prodDownload = $this->actingAs($user)->get(route('products.documents.download', ['productId' => $product->id, 'docId' => $coaDoc->id]))->assertOk();
    expect($prodDownload->headers->get('Content-Type'))->not->toBeEmpty();
    expect($prodDownload->headers->get('Content-Disposition'))->toContain('attachment');
});

test('area A: legacy files stored on public disk remain readable via authenticated routes', function () {
    $tenant = createSecurityTenant('a-legacy');
    $user = createSecurityUser($tenant, 'ADMIN', 'admin_legacy');
    [$customer, $product] = createTenantCustomerAndProduct($tenant, 'LEG');

    [$doc, $prodDoc, $shipment] = TenantManager::runAsTenant($tenant, function () use ($tenant, $customer, $product) {
        $docPath = "documents/{$tenant->id}/legacy_po.pdf";
        Storage::disk('public')->put($docPath, '%PDF-1.4 legacy PO content');

        $doc = BusinessDocument::create([
            'tenant_id' => $tenant->id,
            'document_type' => 'PO',
            'document_number' => 'PO-LEG-001',
            'customer_id' => $customer->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        DocumentVersion::create([
            'tenant_id' => $tenant->id,
            'document_id' => $doc->id,
            'version_number' => 1,
            'file_path' => $docPath,
            'file_name' => 'legacy_po.pdf',
            'file_size' => 26,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);

        $prodPath = "product_documents/{$product->id}/legacy_coa.pdf";
        Storage::disk('public')->put($prodPath, '%PDF-1.4 legacy COA content');
        $prodDoc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'legacy_coa.pdf',
            'file_path' => $prodPath,
            'file_size' => 27,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $lrPath = "documents/{$tenant->id}/legacy_lr.pdf";
        Storage::disk('public')->put($lrPath, '%PDF-1.4 legacy LR content');
        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'shipment_number' => 'SHP-LEG-001',
            'shipment_date' => now(),
            'transporter' => 'Legacy Carrier',
            'lr_number' => 'LR-LEG-001',
            'status' => 'DISPATCHED',
            'proof_document_url' => $lrPath,
        ]);

        return [$doc, $prodDoc, $shipment];
    });

    [$docVersionPath, $prodDocPath, $shipmentLrPath] = TenantManager::runAsTenant($tenant, function () use ($doc, $prodDoc, $shipment) {
        return [
            $doc->activeVersion->file_path,
            $prodDoc->file_path,
            $shipment->proof_document_url,
        ];
    });

    expect(resolveStorageDiskForFile($docVersionPath))->toBe('public');
    expect(resolveStorageDiskForFile($prodDocPath))->toBe('public');
    expect(resolveStorageDiskForFile($shipmentLrPath))->toBe('public');

    $legDocPreview = $this->actingAs($user)->get(route('documents.preview', $doc->id))->assertOk();
    $legDocPreview->assertHeader('Content-Type', 'application/pdf');
    expect($legDocPreview->headers->get('Content-Disposition'))->toContain('inline');

    $legDocDownload = $this->actingAs($user)->get(route('documents.download', $doc->id))->assertOk();
    expect($legDocDownload->headers->get('Content-Type'))->not->toBeEmpty();
    expect($legDocDownload->headers->get('Content-Disposition'))->toContain('attachment');

    $legProdPreview = $this->actingAs($user)->get(route('products.documents.preview', ['productId' => $product->id, 'docId' => $prodDoc->id]))->assertOk();
    $legProdPreview->assertHeader('Content-Type', 'application/pdf');
    expect($legProdPreview->headers->get('Content-Disposition'))->toContain('inline');

    $legProdDownload = $this->actingAs($user)->get(route('products.documents.download', ['productId' => $product->id, 'docId' => $prodDoc->id]))->assertOk();
    expect($legProdDownload->headers->get('Content-Type'))->not->toBeEmpty();
    expect($legProdDownload->headers->get('Content-Disposition'))->toContain('attachment');

    $legLrPreview = $this->actingAs($user)->get(route('shipments.lr-preview', $shipment->id))->assertOk();
    expect($legLrPreview->headers->get('Content-Type'))->not->toBeEmpty();
    expect($legLrPreview->headers->get('Content-Disposition'))->toContain('inline');
});

test('area A: cross-tenant document, product document, and shipment LR preview return 404', function () {
    $tenantA = createSecurityTenant('a-cross-a');
    $tenantB = createSecurityTenant('a-cross-b');
    $userA = createSecurityUser($tenantA, 'OWNER', 'owner_a');
    [$customerB, $productB] = createTenantCustomerAndProduct($tenantB, 'XB');

    [$docB, $prodDocB, $shipmentB] = TenantManager::runAsTenant($tenantB, function () use ($tenantB, $customerB, $productB) {
        $docPath = "documents/{$tenantB->id}/tenant_b_doc.pdf";
        Storage::disk('local')->put($docPath, 'Tenant B secret');

        $docB = BusinessDocument::create([
            'tenant_id' => $tenantB->id,
            'document_type' => 'INVOICE',
            'document_number' => 'INV-TB-001',
            'customer_id' => $customerB->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        DocumentVersion::create([
            'tenant_id' => $tenantB->id,
            'document_id' => $docB->id,
            'version_number' => 1,
            'file_path' => $docPath,
            'file_name' => 'tenant_b_doc.pdf',
            'file_size' => 15,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);

        $prodPath = "product_documents/{$productB->id}/tb_coa.pdf";
        Storage::disk('local')->put($prodPath, 'Tenant B product COA');
        $prodDocB = ProductDocument::create([
            'tenant_id' => $tenantB->id,
            'product_id' => $productB->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'tb_coa.pdf',
            'file_path' => $prodPath,
            'file_size' => 20,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $lrPath = "documents/{$tenantB->id}/tb_lr.pdf";
        Storage::disk('local')->put($lrPath, 'Tenant B LR');
        $shipmentB = CommercialShipment::create([
            'tenant_id' => $tenantB->id,
            'shipment_number' => 'SHP-TB-001',
            'shipment_date' => now(),
            'transporter' => 'Carrier B',
            'lr_number' => 'LR-TB-001',
            'status' => 'DISPATCHED',
            'proof_document_url' => $lrPath,
        ]);

        return [$docB, $prodDocB, $shipmentB];
    });

    $this->actingAs($userA)->get(route('documents.show', $docB->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('documents.preview', $docB->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('documents.download', $docB->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('products.documents.preview', ['productId' => $productB->id, 'docId' => $prodDocB->id]))->assertStatus(404);
    $this->actingAs($userA)->get(route('products.documents.download', ['productId' => $productB->id, 'docId' => $prodDocB->id]))->assertStatus(404);
    $this->actingAs($userA)->get(route('shipments.lr-preview', $shipmentB->id))->assertStatus(404);
});

test('area A: TenantController::updateSettings stores org logo on publicAssetStorageDisk and not private local disk', function () {
    $tenant = createSecurityTenant('a-logo');
    $owner = createSecurityUser($tenant, 'OWNER', 'owner_logo');
    $logo = UploadedFile::fake()->image('brand_logo.png', 200, 200);

    $response = $this->actingAs($owner)->post(route('organization.settings.update'), [
        'name' => $tenant->name,
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'primary_color' => '#1e40af',
        'accent_color' => '#70c040',
        'logo' => $logo,
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('success');

    $tenant->refresh();
    expect($tenant->logo_url)->toStartWith('storage/logos/');
    $relativePath = str_replace('storage/', '', $tenant->logo_url);

    Storage::disk(publicAssetStorageDisk())->assertExists($relativePath);
    Storage::disk('local')->assertMissing($relativePath);
});

// ============================================================================
// AREA B: TenantController RBAC & Privilege Escalation Prevention
// ============================================================================

test('area B: non-admin roles including Spatie VIEWER with stale legacy ADMIN role receive 403 on all organization routes', function (string $spatieRole, ?string $legacyRole) {
    $tenant = createSecurityTenant('b-nonadmin-'.strtolower($spatieRole));
    $actor = createSecurityUser($tenant, $spatieRole, 'nonadmin', $legacyRole);
    $target = createSecurityUser($tenant, 'SALES', 'target_member');

    $this->actingAs($actor)->get(route('organization.settings'))->assertForbidden();

    $this->actingAs($actor)->post(route('organization.settings.update'), [
        'name' => 'Hijacked Corp Name',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
    ])->assertForbidden();

    $this->actingAs($actor)->get(route('organization.team'))->assertForbidden();

    $this->actingAs($actor)->post(route('organization.team.invite'), [
        'first_name' => 'Rogue',
        'last_name' => 'User',
        'email' => 'rogue_'.uniqid().'@example.com',
        'role' => 'ADMIN',
        'password' => 'secret123',
    ])->assertForbidden();

    $this->actingAs($actor)->post(route('organization.team.remove', $target->id))->assertForbidden();

    expect($tenant->fresh()->name)->not->toBe('Hijacked Corp Name');
    expect(User::find($target->id))->not->toBeNull();
})->with([
    'VIEWER with stale legacy ADMIN' => ['VIEWER', 'ADMIN'],
    'SALES' => ['SALES', 'SALES'],
    'DISPATCH' => ['DISPATCH', 'DISPATCH'],
    'ACCOUNTS' => ['ACCOUNTS', 'ACCOUNTS'],
]);

test('area B: ADMIN and MANAGING_DIRECTOR can manage org settings and non-OWNER members but get 403 on OWNER invite or removal', function (string $adminRole) {
    $tenant = createSecurityTenant('b-adm-'.strtolower($adminRole));
    $owner = createSecurityUser($tenant, 'OWNER', 'tenant_owner');
    $admin = createSecurityUser($tenant, $adminRole, 'tenant_admin');
    $staff = createSecurityUser($tenant, 'DISPATCH', 'tenant_staff');

    // Allowed: view & update settings
    $this->actingAs($admin)->get(route('organization.settings'))->assertOk();
    $this->actingAs($admin)->post(route('organization.settings.update'), [
        'name' => "Updated By {$adminRole}",
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
    ])->assertRedirect()->assertSessionHas('success');

    // Allowed: view team & invite non-OWNER role
    $this->actingAs($admin)->get(route('organization.team'))->assertOk();
    $inviteEmail = 'invited_sales_'.uniqid().'@example.com';
    $this->actingAs($admin)->post(route('organization.team.invite'), [
        'first_name' => 'Priya',
        'last_name' => 'Sharma',
        'email' => $inviteEmail,
        'role' => 'SALES',
        'password' => 'secret123',
    ])->assertRedirect()->assertSessionHas('success');
    expect(User::where('email', $inviteEmail)->exists())->toBeTrue();

    // Allowed: remove non-OWNER member
    $this->actingAs($admin)->post(route('organization.team.remove', $staff->id))
        ->assertRedirect()
        ->assertSessionHas('success');
    expect(User::find($staff->id))->toBeNull();

    // Forbidden (403): invite OWNER
    $ownerInviteEmail = 'escalated_owner_'.uniqid().'@example.com';
    $this->actingAs($admin)->post(route('organization.team.invite'), [
        'first_name' => 'Fake',
        'last_name' => 'Owner',
        'email' => $ownerInviteEmail,
        'role' => 'OWNER',
        'password' => 'secret123',
    ])->assertForbidden();
    expect(User::where('email', $ownerInviteEmail)->exists())->toBeFalse();

    // Forbidden (403): remove OWNER
    $this->actingAs($admin)->post(route('organization.team.remove', $owner->id))->assertForbidden();
    expect(User::find($owner->id))->not->toBeNull();
})->with(['ADMIN', 'MANAGING_DIRECTOR']);

test('area B: OWNER can invite and remove another OWNER when >=2 active OWNERs exist, but cannot remove last active OWNER or self', function () {
    $tenant = createSecurityTenant('b-owner');
    $owner1 = createSecurityUser($tenant, 'OWNER', 'owner1');

    // Invite a second OWNER (allowed for OWNER)
    $owner2Email = 'owner2_'.uniqid().'@example.com';
    $this->actingAs($owner1)->post(route('organization.team.invite'), [
        'first_name' => 'Second',
        'last_name' => 'Owner',
        'email' => $owner2Email,
        'role' => 'OWNER',
        'password' => 'secret123',
    ])->assertRedirect()->assertSessionHas('success');

    $owner2 = User::where('email', $owner2Email)->firstOrFail();
    expect($owner2->hasRole('OWNER'))->toBeTrue();

    // Self-removal returns error without deleting self
    $this->actingAs($owner1)->post(route('organization.team.remove', $owner1->id))
        ->assertRedirect()
        ->assertSessionHas('error');
    expect(User::find($owner1->id))->not->toBeNull();

    // Remove owner2 while owner1 remains active (allowed)
    $this->actingAs($owner1)->post(route('organization.team.remove', $owner2->id))
        ->assertRedirect()
        ->assertSessionHas('success');
    expect(User::find($owner2->id))->toBeNull();

    // Create an INACTIVE second OWNER and another ADMIN; owner1 is still the LAST active OWNER
    $inactiveOwner = createSecurityUser($tenant, 'OWNER', 'inactive_owner', 'OWNER', false);
    $admin = createSecurityUser($tenant, 'ADMIN', 'helper_admin');

    // Make owner1 inactive? No, test owner2 as active removing owner1 when only 1 active owner would remain:
    // Re-add active owner2, verify admin cannot remove owner1, and inactiveOwner cannot satisfy active OWNER count
    $activeOwner2 = createSecurityUser($tenant, 'OWNER', 'active_owner2');

    // Now activeOwner2 removes owner1 (succeeds because activeOwner2 remains active)
    $this->actingAs($activeOwner2)->post(route('organization.team.remove', $owner1->id))
        ->assertRedirect()
        ->assertSessionHas('success');
    expect(User::find($owner1->id))->toBeNull();

    // Verify if another active OWNER tries to remove the only remaining active OWNER (via Policy/HTTP):
    // Since only activeOwner2 (active) and inactiveOwner (inactive) exist, activeOwner2 cannot remove inactiveOwner?
    // Wait: inactiveOwner has is_active=false, and activeOwner2 is the remaining active OWNER; removing activeOwner2 by another OWNER isn't possible if there's only 1 active OWNER!
    // Verify TenantPolicy directly for removing the last active OWNER even if an inactive OWNER exists:
    $thirdActor = createSecurityUser($tenant, 'OWNER', 'third_owner', 'OWNER', true);
    // Deactivate thirdActor in DB so activeOwner2 is the sole remaining active OWNER
    $thirdActor->forceFill(['is_active' => false])->save();

    $this->actingAs($thirdActor)->post(route('organization.team.remove', $activeOwner2->id))->assertForbidden();
    expect(User::find($activeOwner2->id))->not->toBeNull();
    expect(User::find($inactiveOwner->id))->not->toBeNull();
    expect(User::find($admin->id))->not->toBeNull();
});

test('area B: cross-tenant organization.team.remove returns 404 and leaves Tenant B member intact', function () {
    $tenantA = createSecurityTenant('b-cross-a');
    $tenantB = createSecurityTenant('b-cross-b');
    $ownerA = createSecurityUser($tenantA, 'OWNER', 'owner_a');
    $memberB = createSecurityUser($tenantB, 'SALES', 'member_b');

    $this->actingAs($ownerA)
        ->post(route('organization.team.remove', $memberB->id))
        ->assertStatus(404);

    expect(User::find($memberB->id))->not->toBeNull();
});

// ============================================================================
// AREA C: /cache-clear Authentication & Authorization
// ============================================================================

test('area C: unauthenticated GET /cache-clear returns 405 and unauthenticated POST /cache-clear redirects to login', function () {
    $this->get('/cache-clear')->assertStatus(405);

    $this->post('/cache-clear')->assertRedirect(route('login'));
});

test('area C: authenticated non-admin receives 403 on POST /cache-clear', function () {
    $tenant = createSecurityTenant('c-viewer');
    $viewer = createSecurityUser($tenant, 'VIEWER', 'viewer_cache', 'ADMIN');

    $this->actingAs($viewer)->post('/cache-clear')->assertForbidden();
});

test('area C: authenticated OWNER and ADMIN can invoke POST /cache-clear and redirect to dashboard with success', function (string $role) {
    $tenant = createSecurityTenant('c-'.strtolower($role));
    $adminUser = createSecurityUser($tenant, $role, 'cache_admin');

    Artisan::shouldReceive('call')->with('optimize:clear')->once()->andReturn(0);
    Artisan::shouldReceive('call')->with('config:cache')->once()->andReturn(0);
    Artisan::shouldReceive('call')->with('route:cache')->once()->andReturn(0);
    Artisan::shouldReceive('call')->with('view:cache')->once()->andReturn(0);
    Artisan::shouldReceive('call')->with('event:cache')->once()->andReturn(0);

    $response = $this->actingAs($adminUser)->post(route('cache.clear'));
    $response->assertRedirect(route('dashboard'));
    $response->assertSessionHas('success', 'Cache cleared!');
})->with(['OWNER', 'ADMIN']);

// ============================================================================
// AREA D: Subordinate Table Tenant Isolation & Scoped LR / AWB Uniques
// ============================================================================

test('area D: Contact, CourierShipment, AiInsight, DocumentVersion, and Notification fail closed without tenant context', function () {
    TenantManager::clear();

    expect(fn () => Contact::create(['customer_id' => 1, 'name' => 'No Tenant']))
        ->toThrow(InvalidArgumentException::class, 'without a valid tenant context');

    expect(fn () => CourierShipment::create(['sample_id' => 1, 'tracking_number' => 'TRK-0', 'provider' => 'DTDC']))
        ->toThrow(InvalidArgumentException::class, 'without a valid tenant context');

    expect(fn () => AiInsight::create([
        'customer_id' => 1,
        'insight_type' => 'RISK',
        'priority' => 'HIGH',
        'summary' => 'Test',
        'rationale' => 'Test rationale',
        'recommended_action' => 'Test action',
    ]))->toThrow(InvalidArgumentException::class, 'without a valid tenant context');

    expect(fn () => DocumentVersion::create(['document_id' => 1, 'version_number' => 1, 'file_path' => 'x.pdf', 'file_name' => 'x.pdf']))
        ->toThrow(InvalidArgumentException::class, 'without a valid tenant context');

    expect(fn () => Notification::create(['category' => 'ALERT', 'title' => 'T', 'message' => 'M']))
        ->toThrow(InvalidArgumentException::class, 'without a valid tenant context');
});

test('area D: Contact, CourierShipment, AiInsight, DocumentVersion, and Notification auto-populate tenant_id and isolate queries across tenants', function () {
    $tenantA = createSecurityTenant('d-sub-a');
    $tenantB = createSecurityTenant('d-sub-b');

    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'DA');
    [$custB, $prodB] = createTenantCustomerAndProduct($tenantB, 'DB');

    $recordsA = TenantManager::runAsTenant($tenantA, function () use ($custA, $prodA) {
        $contact = Contact::create([
            'customer_id' => $custA->id,
            'name' => 'Alpha Contact',
            'phone' => '9898000001',
            'is_primary' => true,
        ]);
        $sample = Sample::create([
            'customer_id' => $custA->id,
            'product_id' => $prodA->id,
            'sample_number' => 'SMP-DA-001',
            'quantity' => 100,
            'delivery_status' => 'IN_TRANSIT',
        ]);
        $courier = CourierShipment::create([
            'sample_id' => $sample->id,
            'tracking_number' => 'TRK-DA-001',
            'provider' => 'BlueDart',
            'status' => 'IN_TRANSIT',
        ]);
        $insight = AiInsight::create([
            'customer_id' => $custA->id,
            'insight_type' => 'REPEAT_ORDER',
            'priority' => 'HIGH',
            'summary' => 'Alpha insight',
            'rationale' => 'Consistent monthly repeat volume.',
            'recommended_action' => 'Schedule Q4 supply contract renewal.',
        ]);
        $doc = BusinessDocument::create([
            'document_type' => 'PO',
            'document_number' => 'PO-DA-001',
            'customer_id' => $custA->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        $docVer = DocumentVersion::create([
            'document_id' => $doc->id,
            'version_number' => 1,
            'file_path' => 'documents/a/po.pdf',
            'file_name' => 'po.pdf',
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);
        $notif = Notification::create([
            'category' => 'PAYMENT',
            'title' => 'Alpha Notification',
            'message' => 'Tenant A only',
            'priority' => 'HIGH',
        ]);

        return compact('contact', 'courier', 'insight', 'docVer', 'notif');
    });

    $recordsB = TenantManager::runAsTenant($tenantB, function () use ($custB, $prodB) {
        $contact = Contact::create([
            'customer_id' => $custB->id,
            'name' => 'Beta Contact',
            'phone' => '9898000002',
            'is_primary' => true,
        ]);
        $sample = Sample::create([
            'customer_id' => $custB->id,
            'product_id' => $prodB->id,
            'sample_number' => 'SMP-DB-001',
            'quantity' => 150,
            'delivery_status' => 'IN_TRANSIT',
        ]);
        $courier = CourierShipment::create([
            'sample_id' => $sample->id,
            'tracking_number' => 'TRK-DB-001',
            'provider' => 'DTDC',
            'status' => 'IN_TRANSIT',
        ]);
        $insight = AiInsight::create([
            'customer_id' => $custB->id,
            'insight_type' => 'OVERDUE_RISK',
            'priority' => 'MEDIUM',
            'summary' => 'Beta insight',
            'rationale' => 'Invoice aging exceeded 45 days.',
            'recommended_action' => 'Follow up with accounts team.',
        ]);
        $doc = BusinessDocument::create([
            'document_type' => 'PO',
            'document_number' => 'PO-DB-001',
            'customer_id' => $custB->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        $docVer = DocumentVersion::create([
            'document_id' => $doc->id,
            'version_number' => 1,
            'file_path' => 'documents/b/po.pdf',
            'file_name' => 'po.pdf',
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);
        $notif = Notification::create([
            'category' => 'DISPATCH',
            'title' => 'Beta Notification',
            'message' => 'Tenant B only',
            'priority' => 'LOW',
        ]);

        return compact('contact', 'courier', 'insight', 'docVer', 'notif');
    });

    foreach ($recordsA as $model) {
        expect((int) $model->tenant_id)->toBe((int) $tenantA->id);
    }
    foreach ($recordsB as $model) {
        expect((int) $model->tenant_id)->toBe((int) $tenantB->id);
    }

    // Fail-closed when TenantManager is cleared
    TenantManager::clear();
    expect(Contact::count())->toBe(0);
    expect(CourierShipment::count())->toBe(0);
    expect(AiInsight::count())->toBe(0);
    expect(DocumentVersion::count())->toBe(0);
    expect(Notification::count())->toBe(0);

    // Tenant A scope sees only Tenant A rows
    TenantManager::setTenant($tenantA);
    expect(Contact::pluck('id')->all())->toBe([$recordsA['contact']->id]);
    expect(CourierShipment::pluck('id')->all())->toBe([$recordsA['courier']->id]);
    expect(AiInsight::pluck('id')->all())->toBe([$recordsA['insight']->id]);
    expect(DocumentVersion::pluck('id')->all())->toBe([$recordsA['docVer']->id]);
    expect(Notification::pluck('id')->all())->toBe([$recordsA['notif']->id]);

    // Tenant B scope sees only Tenant B rows
    TenantManager::setTenant($tenantB);
    expect(Contact::pluck('id')->all())->toBe([$recordsB['contact']->id]);
    expect(CourierShipment::pluck('id')->all())->toBe([$recordsB['courier']->id]);
    expect(AiInsight::pluck('id')->all())->toBe([$recordsB['insight']->id]);
    expect(DocumentVersion::pluck('id')->all())->toBe([$recordsB['docVer']->id]);
    expect(Notification::pluck('id')->all())->toBe([$recordsB['notif']->id]);
});

test('area D: different tenants can use identical lr_number and awb_number via HTTP while same-tenant duplicates fail validation', function () {
    $tenantA = createSecurityTenant('d-uniq-a');
    $tenantB = createSecurityTenant('d-uniq-b');
    $userA = createSecurityUser($tenantA, 'ADMIN', 'uniq_a');
    $userB = createSecurityUser($tenantB, 'ADMIN', 'uniq_b');

    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'UA');
    [$custB, $prodB] = createTenantCustomerAndProduct($tenantB, 'UB');

    $orderItemA = TenantManager::runAsTenant($tenantA, function () use ($tenantA, $custA, $prodA) {
        $order = SalesOrder::create([
            'tenant_id' => $tenantA->id,
            'customer_id' => $custA->id,
            'order_number' => 'SO-UA-001',
            'order_date' => now(),
            'total_amount' => 150000,
            'status' => 'CONFIRMED',
        ]);

        return SalesOrderItem::create([
            'tenant_id' => $tenantA->id,
            'sales_order_id' => $order->id,
            'product_id' => $prodA->id,
            'order_qty' => 1000,
            'shipped_qty' => 0,
            'balance_qty' => 1000,
            'rate' => 150,
            'order_value' => 150000,
        ]);
    });

    $orderItemB = TenantManager::runAsTenant($tenantB, function () use ($tenantB, $custB, $prodB) {
        $order = SalesOrder::create([
            'tenant_id' => $tenantB->id,
            'customer_id' => $custB->id,
            'order_number' => 'SO-UB-001',
            'order_date' => now(),
            'total_amount' => 150000,
            'status' => 'CONFIRMED',
        ]);

        return SalesOrderItem::create([
            'tenant_id' => $tenantB->id,
            'sales_order_id' => $order->id,
            'product_id' => $prodB->id,
            'order_qty' => 1000,
            'shipped_qty' => 0,
            'balance_qty' => 1000,
            'rate' => 150,
            'order_value' => 150000,
        ]);
    });

    $sharedLr = 'LR-SHARED-2026-001';
    $sharedAwb = 'AWB-SHARED-2026-001';

    // Tenant A creates shipment with shared LR & sample with shared AWB
    $this->actingAs($userA)->post(route('shipments.store'), [
        'transporter' => 'Carrier Alpha',
        'lr_number' => $sharedLr,
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
        'items' => [['sales_order_item_id' => $orderItemA->id, 'quantity' => 200]],
    ])->assertRedirect(route('shipments.index'))->assertSessionHas('success');

    $this->actingAs($userA)->post(route('samples.store'), [
        'customer_id' => $custA->id,
        'product_id' => $prodA->id,
        'quantity' => 250,
        'uom' => 'GMS',
        'courier_provider' => 'DTDC Express',
        'awb_number' => $sharedAwb,
    ])->assertSessionHas('success');

    // Tenant B independently uses the exact same LR and AWB numbers
    $this->actingAs($userB)->post(route('shipments.store'), [
        'transporter' => 'Carrier Beta',
        'lr_number' => $sharedLr,
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
        'items' => [['sales_order_item_id' => $orderItemB->id, 'quantity' => 300]],
    ])->assertRedirect(route('shipments.index'))->assertSessionHas('success');

    $this->actingAs($userB)->post(route('samples.store'), [
        'customer_id' => $custB->id,
        'product_id' => $prodB->id,
        'quantity' => 500,
        'uom' => 'GMS',
        'courier_provider' => 'BlueDart',
        'awb_number' => $sharedAwb,
    ])->assertSessionHas('success');

    // Same-tenant duplicate LR and AWB must fail validation
    $this->actingAs($userA)->post(route('shipments.store'), [
        'transporter' => 'Carrier Alpha',
        'lr_number' => $sharedLr,
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
        'items' => [['sales_order_item_id' => $orderItemA->id, 'quantity' => 100]],
    ])->assertSessionHasErrors('lr_number');

    $this->actingAs($userA)->post(route('samples.store'), [
        'customer_id' => $custA->id,
        'product_id' => $prodA->id,
        'quantity' => 100,
        'uom' => 'GMS',
        'courier_provider' => 'DTDC Express',
        'awb_number' => $sharedAwb,
    ])->assertSessionHasErrors('awb_number');

    expect(CommercialShipment::withoutGlobalScopes()->where('lr_number', $sharedLr)->count())->toBe(2);
    expect(Sample::withoutGlobalScopes()->where('awb_number', $sharedAwb)->count())->toBe(2);
});

test('area A: TenantController::updateSettings remove_logo=1 deletes logo from publicAssetStorageDisk', function () {
    $tenant = createSecurityTenant('a-rmlogo');
    $owner = createSecurityUser($tenant, 'OWNER', 'owner_rmlogo');

    $logoPath = 'logos/existing_brand.png';
    Storage::disk('public')->put($logoPath, 'fake-png-bytes');
    $tenant->update(['logo_url' => "storage/{$logoPath}"]);

    $response = $this->actingAs($owner)->post(route('organization.settings.update'), [
        'name' => $tenant->name,
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'remove_logo' => '1',
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('success');

    $tenant->refresh();
    expect($tenant->logo_url)->toBeNull();
    Storage::disk('public')->assertMissing($logoPath);
});

test('area A: ProductDocumentController::getDocuments masks file_url behind preview_url when b2 private visibility is active', function () {
    Storage::fake('b2');
    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key_id');
    Config::set('filesystems.disks.b2.visibility', 'private');

    $tenant = createSecurityTenant('a-b2mask');
    $user = createSecurityUser($tenant, 'ADMIN', 'admin_b2mask');
    [$customer, $product] = createTenantCustomerAndProduct($tenant, 'B2M');

    [$photo, $coa] = TenantManager::runAsTenant($tenant, function () use ($tenant, $product) {
        $photoPath = "product_documents/{$product->id}/b2_photo.jpg";
        $coaPath = "product_documents/{$product->id}/b2_coa.pdf";
        Storage::disk('b2')->put($photoPath, 'b2 photo bytes');
        Storage::disk('b2')->put($coaPath, 'b2 coa bytes');

        $photo = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_PHOTO,
            'file_name' => 'b2_photo.jpg',
            'file_path' => $photoPath,
            'file_size' => 14,
            'mime_type' => 'image/jpeg',
            'is_primary' => true,
        ]);

        $coa = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'b2_coa.pdf',
            'file_path' => $coaPath,
            'file_size' => 12,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        return [$photo, $coa];
    });

    $resp = $this->actingAs($user)->getJson(route('products.documents.api', $product->id));
    $resp->assertOk();

    $expectedPhotoPreview = route('products.documents.preview', ['productId' => $product->id, 'docId' => $photo->id]);
    $expectedCoaPreview = route('products.documents.preview', ['productId' => $product->id, 'docId' => $coa->id]);

    expect($resp->json('photos.0.file_url'))->toBe($expectedPhotoPreview);
    expect($resp->json('documents.0.file_url'))->toBe($expectedCoaPreview);
});

test('area D: ShipmentController::update allows cross-tenant same lr_number while blocking same-tenant collision', function () {
    $tenantA = createSecurityTenant('d-shpupd-a');
    $tenantB = createSecurityTenant('d-shpupd-b');
    $userA = createSecurityUser($tenantA, 'ADMIN', 'shpupd_a');
    $userB = createSecurityUser($tenantB, 'ADMIN', 'shpupd_b');

    [$shpA1, $shpA2] = TenantManager::runAsTenant($tenantA, function () use ($tenantA) {
        $s1 = CommercialShipment::create([
            'tenant_id' => $tenantA->id,
            'shipment_number' => 'SHP-UA-1',
            'shipment_date' => now(),
            'transporter' => 'Carrier A',
            'lr_number' => 'LR-UPD-A1',
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);
        $s2 = CommercialShipment::create([
            'tenant_id' => $tenantA->id,
            'shipment_number' => 'SHP-UA-2',
            'shipment_date' => now(),
            'transporter' => 'Carrier A',
            'lr_number' => 'LR-UPD-A2',
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);

        return [$s1, $s2];
    });

    $shpB1 = TenantManager::runAsTenant($tenantB, function () use ($tenantB) {
        return CommercialShipment::create([
            'tenant_id' => $tenantB->id,
            'shipment_number' => 'SHP-UB-1',
            'shipment_date' => now(),
            'transporter' => 'Carrier B',
            'lr_number' => 'LR-UPD-B1',
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);
    });

    // Tenant B updates its shipment to use Tenant A's LR number -> allowed
    $this->actingAs($userB)->post(route('shipments.update', $shpB1->id), [
        'transporter' => 'Carrier B',
        'lr_number' => 'LR-UPD-A1',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ])->assertRedirect(route('shipments.index'))->assertSessionHas('success');

    expect($shpB1->fresh()->lr_number)->toBe('LR-UPD-A1');

    // Tenant A updates shpA1 keeping its own LR number -> allowed (ignore self)
    $this->actingAs($userA)->post(route('shipments.update', $shpA1->id), [
        'transporter' => 'Carrier A Updated',
        'lr_number' => 'LR-UPD-A1',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ])->assertRedirect(route('shipments.index'))->assertSessionHas('success');

    // Tenant A updates shpA2 to collide with shpA1's LR number -> fails validation
    $this->actingAs($userA)->post(route('shipments.update', $shpA2->id), [
        'transporter' => 'Carrier A',
        'lr_number' => 'LR-UPD-A1',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ])->assertSessionHasErrors('lr_number');
});

test('area D: SampleController::update allows cross-tenant same awb_number while blocking same-tenant collision', function () {
    $tenantA = createSecurityTenant('d-smpupd-a');
    $tenantB = createSecurityTenant('d-smpupd-b');
    $userA = createSecurityUser($tenantA, 'ADMIN', 'smpupd_a');
    $userB = createSecurityUser($tenantB, 'ADMIN', 'smpupd_b');

    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'SA');
    [$custB, $prodB] = createTenantCustomerAndProduct($tenantB, 'SB');

    [$smpA1, $smpA2] = TenantManager::runAsTenant($tenantA, function () use ($tenantA, $custA, $prodA) {
        $s1 = Sample::create([
            'tenant_id' => $tenantA->id,
            'customer_id' => $custA->id,
            'product_id' => $prodA->id,
            'sample_number' => 'SMP-UA-1',
            'quantity' => 100,
            'awb_number' => 'AWB-UPD-A1',
            'delivery_status' => 'IN_TRANSIT',
        ]);
        $s2 = Sample::create([
            'tenant_id' => $tenantA->id,
            'customer_id' => $custA->id,
            'product_id' => $prodA->id,
            'sample_number' => 'SMP-UA-2',
            'quantity' => 100,
            'awb_number' => 'AWB-UPD-A2',
            'delivery_status' => 'IN_TRANSIT',
        ]);

        return [$s1, $s2];
    });

    $smpB1 = TenantManager::runAsTenant($tenantB, function () use ($tenantB, $custB, $prodB) {
        return Sample::create([
            'tenant_id' => $tenantB->id,
            'customer_id' => $custB->id,
            'product_id' => $prodB->id,
            'sample_number' => 'SMP-UB-1',
            'quantity' => 150,
            'awb_number' => 'AWB-UPD-B1',
            'delivery_status' => 'IN_TRANSIT',
        ]);
    });

    // Tenant B updates its sample to use Tenant A's AWB number -> allowed
    $this->actingAs($userB)->post(route('samples.update', $smpB1->id), [
        'awb_number' => 'AWB-UPD-A1',
        'courier_provider' => 'DTDC Express',
    ])->assertSessionHas('success');

    expect($smpB1->fresh()->awb_number)->toBe('AWB-UPD-A1');

    // Tenant A updates smpA1 keeping its own AWB number -> allowed (ignore self)
    $this->actingAs($userA)->post(route('samples.update', $smpA1->id), [
        'awb_number' => 'AWB-UPD-A1',
        'courier_provider' => 'BlueDart',
    ])->assertSessionHas('success');

    // Tenant A updates smpA2 to collide with smpA1's AWB number -> fails validation
    $this->actingAs($userA)->post(route('samples.update', $smpA2->id), [
        'awb_number' => 'AWB-UPD-A1',
        'courier_provider' => 'DTDC Express',
    ])->assertSessionHasErrors('awb_number');
});

test('area A: ProductDocument and ProductDocumentController mask file_url behind preview_url when s3 private visibility is active', function () {
    Storage::fake('s3');
    Config::set('filesystems.default', 's3');
    Config::set('filesystems.disks.s3.key', 'test_s3_key_id');
    Config::set('filesystems.disks.s3.url', 'https://s3.example.com');

    expect(appStorageDisk())->toBe('s3');
    expect(config('filesystems.disks.s3.visibility'))->toBe('private');

    $tenant = createSecurityTenant('a-s3mask');
    $user = createSecurityUser($tenant, 'ADMIN', 'admin_s3mask');
    [$customer, $product] = createTenantCustomerAndProduct($tenant, 'S3M');

    [$photo, $coa] = TenantManager::runAsTenant($tenant, function () use ($tenant, $product) {
        $photoPath = "product_documents/{$product->id}/s3_photo.jpg";
        $coaPath = "product_documents/{$product->id}/s3_coa.pdf";
        Storage::disk('s3')->put($photoPath, 's3 photo bytes');
        Storage::disk('s3')->put($coaPath, 's3 coa bytes');

        $photo = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_PHOTO,
            'file_name' => 's3_photo.jpg',
            'file_path' => $photoPath,
            'file_size' => 14,
            'mime_type' => 'image/jpeg',
            'is_primary' => true,
        ]);

        $coa = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 's3_coa.pdf',
            'file_path' => $coaPath,
            'file_size' => 12,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        return [$photo, $coa];
    });

    $expectedPhotoPreview = route('products.documents.preview', ['productId' => $product->id, 'docId' => $photo->id]);
    $expectedCoaPreview = route('products.documents.preview', ['productId' => $product->id, 'docId' => $coa->id]);

    expect($photo->file_url)->toBe($expectedPhotoPreview);
    expect($coa->file_url)->toBe($expectedCoaPreview);
    expect($photo->file_url)->not->toContain('s3.example.com');

    $resp = $this->actingAs($user)->getJson(route('products.documents.api', $product->id));
    $resp->assertOk();
    expect($resp->json('photos.0.file_url'))->toBe($expectedPhotoPreview);
    expect($resp->json('documents.0.file_url'))->toBe($expectedCoaPreview);
});

test('area A: TenantController remove_logo=1 deletes remote b2 and s3 logo URLs cleanly', function (string $disk, string $logoUrl, string $objectKey) {
    Storage::fake($disk);
    Config::set('filesystems.default', $disk);
    Config::set("filesystems.disks.{$disk}.key", 'test_cloud_key');
    Config::set("filesystems.disks.{$disk}.bucket", 'vertix-assets');
    Config::set("filesystems.disks.{$disk}.url", 'https://cdn.example.com/vertix-assets');

    $tenant = createSecurityTenant('a-rmcloud-'.$disk);
    $owner = createSecurityUser($tenant, 'OWNER', 'owner_rmcloud_'.$disk);

    Storage::disk($disk)->put($objectKey, 'remote-logo-bytes');
    $tenant->update(['logo_url' => $logoUrl]);

    $response = $this->actingAs($owner)->post(route('organization.settings.update'), [
        'name' => $tenant->name,
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'invoice_prefix' => 'INV-',
        'quotation_prefix' => 'QTN-',
        'po_prefix' => 'PO-',
        'shipment_prefix' => 'SHP-',
        'remove_logo' => '1',
    ]);

    $response->assertRedirect()->assertSessionHas('success');
    expect($tenant->fresh()->logo_url)->toBeNull();
    Storage::disk($disk)->assertMissing($objectKey);
})->with([
    'b2 path-style URL' => ['b2', 'https://s3.us-west-004.backblazeb2.com/vertix-assets/logos/b2_brand.png', 'logos/b2_brand.png'],
    's3 custom CDN URL' => ['s3', 'https://cdn.example.com/vertix-assets/logos/s3_brand.png', 'logos/s3_brand.png'],
]);

test('area B: organization.team renders effective Spatie role badge instead of stale legacy users.role column', function () {
    $tenant = createSecurityTenant('b-teambadge');
    $owner = createSecurityUser($tenant, 'OWNER', 'badge_owner');
    $md = createSecurityUser($tenant, 'MANAGING_DIRECTOR', 'badge_md', 'STAFF');
    $viewerWithStaleAdmin = createSecurityUser($tenant, 'VIEWER', 'badge_viewer', 'ADMIN');

    $resp = $this->actingAs($owner)->get(route('organization.team'));
    $resp->assertOk();
    $resp->assertSee($md->name);
    $resp->assertSee('MANAGING_DIRECTOR');
    $resp->assertSee($viewerWithStaleAdmin->name);
    $resp->assertSee('VIEWER');
    $resp->assertDontSee('🛡️ ADMIN');
});

test('area A: storage:migrate-to-b2 --target-disk=local migrates public files to private local with SHA-256 verification, logos exclusion, idempotency, and two-phase cleanup', function () {
    Storage::disk('public')->put('documents/1/po_001.pdf', 'PO-CONTENT-1');
    Storage::disk('public')->put('shipments_lr/lr_001.pdf', 'LR-CONTENT-1');
    Storage::disk('public')->put('logos/tenant_logo.png', 'PUBLIC-LOGO-BYTES');
    Storage::disk('public')->put('livewire-tmp/temp_upload.tmp', 'TEMP-BYTES');
    Storage::disk('public')->put('.gitignore', "*\n!.gitignore\n");

    // 1. Dry-run with default 'local' disk writes nothing and deletes nothing
    $this->artisan('storage:migrate-to-b2 --dry-run')
        ->expectsOutputToContain('Excluded Public Logos')
        ->assertExitCode(0);

    Storage::disk('local')->assertMissing('documents/1/po_001.pdf');
    Storage::disk('local')->assertMissing('shipments_lr/lr_001.pdf');
    Storage::disk('public')->assertExists('documents/1/po_001.pdf');

    // 2. Live migration without --cleanup preserves sources, excludes logos/tmp/gitignore, preserves paths
    $this->artisan('storage:migrate-to-b2 --target-disk=local')
        ->expectsOutputToContain('Migrated & Verified (SHA-256)')
        ->assertExitCode(0);

    Storage::disk('local')->assertExists('documents/1/po_001.pdf');
    Storage::disk('local')->assertExists('shipments_lr/lr_001.pdf');
    expect(Storage::disk('local')->get('documents/1/po_001.pdf'))->toBe('PO-CONTENT-1');
    expect(Storage::disk('local')->get('shipments_lr/lr_001.pdf'))->toBe('LR-CONTENT-1');
    Storage::disk('local')->assertMissing('logos/tenant_logo.png');
    Storage::disk('local')->assertMissing('livewire-tmp/temp_upload.tmp');
    Storage::disk('local')->assertMissing('.gitignore');

    Storage::disk('public')->assertExists('documents/1/po_001.pdf');
    Storage::disk('public')->assertExists('shipments_lr/lr_001.pdf');
    Storage::disk('public')->assertExists('logos/tenant_logo.png');

    // 3. Re-run is idempotent (already verified skipped)
    $this->artisan('storage:migrate-to-b2 --target-disk=local')
        ->expectsOutputToContain('Already Verified (Skipped)')
        ->assertExitCode(0);

    // 4. Two-phase --cleanup removes verified confidential sources while keeping logos/ intact
    $this->artisan('storage:migrate-to-b2 --target-disk=local --cleanup')
        ->assertExitCode(0);

    Storage::disk('public')->assertMissing('documents/1/po_001.pdf');
    Storage::disk('public')->assertMissing('shipments_lr/lr_001.pdf');
    Storage::disk('public')->assertExists('logos/tenant_logo.png');
    Storage::disk('local')->assertExists('documents/1/po_001.pdf');
    Storage::disk('local')->assertExists('shipments_lr/lr_001.pdf');
});

test('area A: storage:migrate-to-b2 --cleanup deletes ZERO source files when any destination SHA-256 checksum mismatches', function () {
    Storage::disk('public')->put('documents/1/valid_file.pdf', 'VALID-SOURCE-BYTES');
    Storage::disk('public')->put('documents/1/conflict_file.pdf', 'SOURCE-BYTES-ORIGINAL');
    Storage::disk('local')->put('documents/1/conflict_file.pdf', 'DIFFERENT-DEST-BYTES');

    $this->artisan('storage:migrate-to-b2 --target-disk=local --cleanup')
        ->expectsOutputToContain('Checksum mismatch on existing destination')
        ->expectsOutputToContain('Cleanup aborted:')
        ->assertExitCode(1);

    // Both valid and conflicting source files must remain untouched on public disk
    Storage::disk('public')->assertExists('documents/1/valid_file.pdf');
    Storage::disk('public')->assertExists('documents/1/conflict_file.pdf');
    expect(Storage::disk('local')->get('documents/1/conflict_file.pdf'))->toBe('DIFFERENT-DEST-BYTES');
});

test('area D: migration down() throws RuntimeException without dropping composite uniques or deleting rows on cross-tenant duplicate AWB', function () {
    $tenantA = createSecurityTenant('d-down-awb-a');
    $tenantB = createSecurityTenant('d-down-awb-b');
    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'RWA');
    [$custB, $prodB] = createTenantCustomerAndProduct($tenantB, 'RWB');

    $sharedAwb = 'AWB-ROLLBACK-DUP-'.rand(100, 999);

    TenantManager::runAsTenant($tenantA, fn () => Sample::create([
        'tenant_id' => $tenantA->id,
        'customer_id' => $custA->id,
        'product_id' => $prodA->id,
        'sample_number' => 'SMP-RWA-1',
        'quantity' => 100,
        'awb_number' => $sharedAwb,
        'delivery_status' => 'IN_TRANSIT',
    ]));

    TenantManager::runAsTenant($tenantB, fn () => Sample::create([
        'tenant_id' => $tenantB->id,
        'customer_id' => $custB->id,
        'product_id' => $prodB->id,
        'sample_number' => 'SMP-RWB-1',
        'quantity' => 100,
        'awb_number' => $sharedAwb,
        'delivery_status' => 'IN_TRANSIT',
    ]));

    $migration = require base_path('database/migrations/2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques.php');

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'samples.awb_number');

    expect(Schema::hasIndex('samples', 'samples_tenant_id_awb_number_unique'))->toBeTrue();
    expect(Schema::hasIndex('commercial_shipments', 'commercial_shipments_tenant_id_lr_number_unique'))->toBeTrue();
    expect(Sample::withoutGlobalScopes()->where('awb_number', $sharedAwb)->count())->toBe(2);
});

test('area D: migration down() throws RuntimeException without dropping composite uniques or deleting rows on cross-tenant duplicate LR', function () {
    $tenantA = createSecurityTenant('d-down-lr-a');
    $tenantB = createSecurityTenant('d-down-lr-b');
    $sharedLr = 'LR-ROLLBACK-DUP-'.rand(100, 999);

    TenantManager::runAsTenant($tenantA, fn () => CommercialShipment::create([
        'tenant_id' => $tenantA->id,
        'shipment_number' => 'SHP-RLA-1',
        'shipment_date' => now(),
        'transporter' => 'Carrier A',
        'lr_number' => $sharedLr,
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ]));

    TenantManager::runAsTenant($tenantB, fn () => CommercialShipment::create([
        'tenant_id' => $tenantB->id,
        'shipment_number' => 'SHP-RLB-1',
        'shipment_date' => now(),
        'transporter' => 'Carrier B',
        'lr_number' => $sharedLr,
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ]));

    $migration = require base_path('database/migrations/2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques.php');

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'commercial_shipments.lr_number');

    expect(Schema::hasIndex('samples', 'samples_tenant_id_awb_number_unique'))->toBeTrue();
    expect(Schema::hasIndex('commercial_shipments', 'commercial_shipments_tenant_id_lr_number_unique'))->toBeTrue();
    expect(CommercialShipment::withoutGlobalScopes()->where('lr_number', $sharedLr)->count())->toBe(2);
});

test('area A: missing private files fail closed with 404 for authorized users and block unauthorized callers', function () {
    $tenantA = createSecurityTenant('a-missing-a');
    $tenantB = createSecurityTenant('a-missing-b');
    $userA = createSecurityUser($tenantA, 'ADMIN', 'miss_a');
    $userB = createSecurityUser($tenantB, 'ADMIN', 'miss_b');
    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'MSA');

    [$doc, $prodDoc, $shipment] = TenantManager::runAsTenant($tenantA, function () use ($tenantA, $custA, $prodA) {
        $missingDocPath = "documents/{$tenantA->id}/nonexistent_po.pdf";
        $missingProdPath = "product_documents/{$prodA->id}/nonexistent_coa.pdf";
        $missingLrPath = 'shipments_lr/nonexistent_lr.pdf';

        $doc = BusinessDocument::create([
            'tenant_id' => $tenantA->id,
            'document_type' => 'PO',
            'document_number' => 'PO-MISS-001',
            'customer_id' => $custA->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        DocumentVersion::create([
            'tenant_id' => $tenantA->id,
            'document_id' => $doc->id,
            'version_number' => 1,
            'file_path' => $missingDocPath,
            'file_name' => 'nonexistent_po.pdf',
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);

        $prodDoc = ProductDocument::create([
            'tenant_id' => $tenantA->id,
            'product_id' => $prodA->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'nonexistent_coa.pdf',
            'file_path' => $missingProdPath,
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenantA->id,
            'shipment_number' => 'SHP-MISS-001',
            'shipment_date' => now(),
            'transporter' => 'Carrier Missing',
            'lr_number' => 'LR-MISS-001',
            'status' => 'DISPATCHED',
            'proof_document_url' => $missingLrPath,
        ]);

        return [$doc, $prodDoc, $shipment];
    });

    // Unauthenticated callers are redirected / rejected before controller logic
    $this->get(route('documents.preview', $doc->id))->assertRedirect(route('login'));
    $this->get(route('documents.download', $doc->id))->assertRedirect(route('login'));
    $this->get(route('shipments.lr-preview', $shipment->id))->assertRedirect(route('login'));
    $this->get(route('products.documents.preview', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertRedirect(route('login'));
    $this->get(route('products.documents.download', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertRedirect(route('login'));

    // Cross-tenant callers get 404
    $this->actingAs($userB)->get(route('documents.preview', $doc->id))->assertStatus(404);
    $this->actingAs($userB)->get(route('documents.download', $doc->id))->assertStatus(404);
    $this->actingAs($userB)->get(route('shipments.lr-preview', $shipment->id))->assertStatus(404);
    $this->actingAs($userB)->get(route('products.documents.preview', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertStatus(404);
    $this->actingAs($userB)->get(route('products.documents.download', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertStatus(404);

    // Same-tenant callers fail closed with 404 (no 500 or leak) when file is absent everywhere
    $this->actingAs($userA)->get(route('documents.preview', $doc->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('documents.download', $doc->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('shipments.lr-preview', $shipment->id))->assertStatus(404);
    $this->actingAs($userA)->get(route('products.documents.preview', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertStatus(404);
    $this->actingAs($userA)->get(route('products.documents.download', ['productId' => $prodA->id, 'docId' => $prodDoc->id]))->assertStatus(404);
});

test('area A: missing private file falling back to legacy public disk still blocks unauthorized callers and masks URLs', function () {
    $tenantA = createSecurityTenant('a-fb-a');
    $tenantB = createSecurityTenant('a-fb-b');
    $userA = createSecurityUser($tenantA, 'ADMIN', 'fb_a');
    $userB = createSecurityUser($tenantB, 'ADMIN', 'fb_b');
    [$custA, $prodA] = createTenantCustomerAndProduct($tenantA, 'FBA');

    $legacyProdDoc = TenantManager::runAsTenant($tenantA, function () use ($tenantA, $prodA) {
        $path = "product_documents/{$prodA->id}/fallback_coa.pdf";
        Storage::disk('public')->put($path, '%PDF-1.4 fallback coa');

        return ProductDocument::create([
            'tenant_id' => $tenantA->id,
            'product_id' => $prodA->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'fallback_coa.pdf',
            'file_path' => $path,
            'file_size' => 21,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);
    });

    expect(resolveStorageDiskForFile($legacyProdDoc->file_path))->toBe('public');

    // URL accessor still masks legacy public path behind authenticated preview route
    $expectedPreview = route('products.documents.preview', ['productId' => $prodA->id, 'docId' => $legacyProdDoc->id]);
    expect($legacyProdDoc->file_url)->toBe($expectedPreview);
    expect($legacyProdDoc->file_url)->not->toContain('/storage/');

    // Unauthenticated JSON API returns 401; cross-tenant preview returns 404
    $this->getJson(route('products.documents.api', $prodA->id))->assertStatus(401);
    $this->actingAs($userB)->get(route('products.documents.preview', ['productId' => $prodA->id, 'docId' => $legacyProdDoc->id]))->assertStatus(404);

    // Same-tenant authorized user still receives masked URL & 200 OK
    $apiResp = $this->actingAs($userA)->getJson(route('products.documents.api', $prodA->id))->assertOk();
    expect($apiResp->json('documents.0.file_url'))->toBe($expectedPreview);
    $this->actingAs($userA)->get($expectedPreview)->assertOk();
});

test('area A: storage:migrate-to-b2 --target-disk=b2 handles identical duplicate sources across local and public (dry-run, idempotent, and full cleanup)', function () {
    Storage::fake('b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    Config::set('filesystems.disks.b2.bucket', 'test_b2_bucket');

    $dupPath = 'documents/1/identical_dup.pdf';
    Storage::disk('local')->put($dupPath, 'IDENTICAL-BYTES-12345');
    Storage::disk('public')->put($dupPath, 'IDENTICAL-BYTES-12345');

    // 1. Dry-run detects identical copies cleanly without writing to b2 or deleting sources
    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --dry-run')
        ->assertExitCode(0);
    Storage::disk('b2')->assertMissing($dupPath);
    Storage::disk('local')->assertExists($dupPath);
    Storage::disk('public')->assertExists($dupPath);

    // 2. Live migration without --cleanup verifies destination and preserves both sources
    $this->artisan('storage:migrate-to-b2 --target-disk=b2')
        ->assertExitCode(0);
    Storage::disk('b2')->assertExists($dupPath);
    expect(Storage::disk('b2')->get($dupPath))->toBe('IDENTICAL-BYTES-12345');
    Storage::disk('local')->assertExists($dupPath);
    Storage::disk('public')->assertExists($dupPath);

    // 3. Re-run with --cleanup matches idempotently on b2 and deletes BOTH verified duplicate sources
    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->expectsOutputToContain('Already Verified (Skipped)')
        ->assertExitCode(0);

    Storage::disk('b2')->assertExists($dupPath);
    Storage::disk('local')->assertMissing($dupPath);
    Storage::disk('public')->assertMissing($dupPath);
});

test('area A: storage:migrate-to-b2 aborts cleanly without deleting any source when duplicate sources differ in content or size', function (string $localBytes, string $publicBytes) {
    Storage::fake('b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    Config::set('filesystems.disks.b2.bucket', 'test_b2_bucket');

    $cleanPath = 'documents/1/clean_valid.pdf';
    $conflictPath = 'documents/1/conflict_dup.pdf';

    Storage::disk('local')->put($cleanPath, 'CLEAN-FILE-BYTES');
    Storage::disk('local')->put($conflictPath, $localBytes);
    Storage::disk('public')->put($conflictPath, $publicBytes);

    // Dry-run already catches the duplicate conflict
    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --dry-run')
        ->expectsOutputToContain('Duplicate source conflict')
        ->assertExitCode(1);

    // Live --cleanup aborts cleanup across the whole batch (neither clean nor conflicting files deleted)
    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->expectsOutputToContain('Duplicate source conflict')
        ->expectsOutputToContain('Cleanup aborted:')
        ->assertExitCode(1);

    Storage::disk('b2')->assertMissing($conflictPath);
    Storage::disk('local')->assertExists($cleanPath);
    Storage::disk('local')->assertExists($conflictPath);
    Storage::disk('public')->assertExists($conflictPath);
    expect(Storage::disk('local')->get($conflictPath))->toBe($localBytes);
    expect(Storage::disk('public')->get($conflictPath))->toBe($publicBytes);
})->with([
    'different content same byte size' => ['AAA-LOCAL-BYTES!', 'BBB-PUBLIC-BYTE!'],
    'different byte sizes' => ['SHORT-BYTES', 'MUCH-LONGER-PUBLIC-BYTES'],
]);

test('area A: storage:migrate-to-b2 --cleanup aborts all source deletions when a destination SHA-256 mismatch exists alongside matching duplicates', function () {
    Storage::fake('b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    Config::set('filesystems.disks.b2.bucket', 'test_b2_bucket');

    $dupPath = 'documents/1/matching_dup.pdf';
    $mismatchPath = 'documents/1/existing_mismatch.pdf';

    Storage::disk('local')->put($dupPath, 'MATCHING-DUP-BYTES');
    Storage::disk('public')->put($dupPath, 'MATCHING-DUP-BYTES');
    Storage::disk('public')->put($mismatchPath, 'SOURCE-BYTES-V1');
    Storage::disk('b2')->put($mismatchPath, 'CORRUPTED-DEST-BYTES');

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->expectsOutputToContain('Checksum mismatch on existing destination')
        ->expectsOutputToContain('Cleanup aborted:')
        ->assertExitCode(1);

    Storage::disk('local')->assertExists($dupPath);
    Storage::disk('public')->assertExists($dupPath);
    Storage::disk('public')->assertExists($mismatchPath);
    expect(Storage::disk('b2')->get($mismatchPath))->toBe('CORRUPTED-DEST-BYTES');
});

test('area A: dedicated tenants.logo route delivers local and migrated private-B2 logos while preserving legacy storage/logos paths', function () {
    $tenant = createSecurityTenant('a-logo-delivery');
    $owner = createSecurityUser($tenant, 'OWNER', 'logo_owner');

    $logoKey = 'logos/legacy_brand.png';
    $logoBytes = 'PNG-BRAND-BYTES';
    Storage::disk('public')->put($logoKey, $logoBytes);
    $tenant->update(['logo_url' => 'storage/'.$logoKey]);

    // 1. Local mode serves via dedicated route cleanly even without public/storage symlink
    expect($tenant->resolved_logo_url)->toBe(route('tenants.logo', ['tenant' => $tenant->id]));
    $this->actingAs($owner)->get(route('organization.settings'))
        ->assertOk()
        ->assertSee(route('tenants.logo', ['tenant' => $tenant->id]));

    $logoResp = $this->get(route('tenants.logo', ['tenant' => $tenant->id]));
    $logoResp->assertOk();
    $logoResp->assertHeader('Content-Type', 'image/png');
    $logoResp->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($logoResp->streamedContent())->toBe($logoBytes);

    // 2. Migrate to private B2 with --cleanup (deletes local logos/* while DB still holds 'storage/logos/...')
    Storage::fake('b2');
    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    Config::set('filesystems.disks.b2.bucket', 'private-erp-bucket');
    Config::set('filesystems.disks.b2.visibility', 'private');

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->assertExitCode(0);

    Storage::disk('public')->assertMissing($logoKey);
    Storage::disk('b2')->assertExists($logoKey);

    // Legacy DB value ('storage/logos/...') still resolves and streams from private B2 without anonymous bucket URL
    expect($tenant->fresh()->resolved_logo_url)->toBe(route('tenants.logo', ['tenant' => $tenant->id]));
    $b2Resp = $this->get(route('tenants.logo', ['tenant' => $tenant->id]));
    $b2Resp->assertOk();
    $b2Resp->assertHeader('Content-Type', 'image/png');
    expect($b2Resp->streamedContent())->toBe($logoBytes);
});

test('area A: dedicated tenants.logo route supports full B2/S3 URLs, rejects missing or invalid paths, and never exposes confidential documents', function () {
    Storage::fake('b2');
    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    Config::set('filesystems.disks.b2.bucket', 'vertix-assets');
    Config::set('filesystems.disks.b2.url', 'https://cdn.example.com/vertix-assets');

    // Full remote B2/S3 URL resolves cleanly
    $cloudTenant = createSecurityTenant('a-logo-cloud');
    Storage::disk('b2')->put('logos/cloud_logo.webp', 'WEBP-BYTES');
    $cloudTenant->update(['logo_url' => 'https://cdn.example.com/vertix-assets/logos/cloud_logo.webp']);

    expect($cloudTenant->resolved_logo_url)->toBe(route('tenants.logo', ['tenant' => $cloudTenant->id]));
    $cloudResp = $this->get(route('tenants.logo', ['tenant' => $cloudTenant->id]));
    $cloudResp->assertOk();
    $cloudResp->assertHeader('Content-Type', 'image/webp');
    expect($cloudResp->streamedContent())->toBe('WEBP-BYTES');

    // Confidential documents on local private disk or public disk cannot be read via tenants.logo
    Storage::disk('local')->put('documents/1/secret_po.pdf', 'SECRET-PDF');
    Storage::disk('public')->put('documents/1/secret_po.pdf', 'SECRET-PDF');
    Storage::disk('public')->put('logos/not_an_image.php', '<?php echo 1;');

    $invalidCases = [
        'null logo' => null,
        'missing file in logos' => 'storage/logos/does_not_exist.png',
        'confidential document relative path' => 'documents/1/secret_po.pdf',
        'confidential document storage prefix' => 'storage/documents/1/secret_po.pdf',
        'traversal attempt' => 'logos/../../documents/1/secret_po.pdf',
        'non-image extension inside logos' => 'storage/logos/not_an_image.php',
    ];

    foreach ($invalidCases as $label => $badUrl) {
        $t = createSecurityTenant('a-bad-logo-'.md5((string) $label));
        $t->update(['logo_url' => $badUrl]);

        $this->get(route('tenants.logo', ['tenant' => $t->id]))->assertStatus(404);
        if ($label !== 'missing file in logos' && $label !== 'non-image extension inside logos') {
            expect($t->resolved_logo_url)->toBeNull();
        }
    }

    // Organization settings hides invalid logo and renders gracefully without broken link
    $badTenant = createSecurityTenant('a-bad-settings');
    $badTenant->update(['logo_url' => '../documents/1/secret_po.pdf']);
    $owner = createSecurityUser($badTenant, 'OWNER', 'bad_logo_owner');
    $this->actingAs($owner)->get(route('organization.settings'))
        ->assertOk()
        ->assertDontSee(route('tenants.logo', ['tenant' => $badTenant->id]));
});

test('area A: FILESYSTEM_LEGACY_PUBLIC_FALLBACK toggles confidential public fallback independently of tenant logo delivery', function () {
    // Backward-compatible default is enabled (true)
    expect(config('filesystems.legacy_public_fallback'))->toBeTrue();

    $tenant = createSecurityTenant('a-fb-toggle');
    $user = createSecurityUser($tenant, 'ADMIN', 'fb_toggle_admin');
    [$cust, $prod] = createTenantCustomerAndProduct($tenant, 'FBT');

    $docPath = "documents/{$tenant->id}/legacy_only_po.pdf";
    $prodPath = "product_documents/{$prod->id}/legacy_only_coa.pdf";
    $lrPath = "shipments_lr/{$tenant->id}/legacy_only_lr.pdf";
    $logoPath = 'logos/legacy_brand_independent.png';

    Storage::disk('public')->put($docPath, '%PDF-1.4 legacy doc');
    Storage::disk('public')->put($prodPath, '%PDF-1.4 legacy prod doc');
    Storage::disk('public')->put($lrPath, '%PDF-1.4 legacy lr');
    Storage::disk('public')->put($logoPath, 'PNG-INDEPENDENT-LOGO');
    $tenant->update(['logo_url' => 'storage/'.$logoPath]);

    [$doc, $prodDoc, $shipment] = TenantManager::runAsTenant($tenant, function () use ($tenant, $cust, $prod, $docPath, $prodPath, $lrPath) {
        $doc = BusinessDocument::create([
            'tenant_id' => $tenant->id,
            'document_type' => 'PO',
            'document_number' => 'PO-FBT-001',
            'customer_id' => $cust->id,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);
        DocumentVersion::create([
            'tenant_id' => $tenant->id,
            'document_id' => $doc->id,
            'version_number' => 1,
            'file_path' => $docPath,
            'file_name' => 'legacy_only_po.pdf',
            'file_size' => 19,
            'mime_type' => 'application/pdf',
            'is_active' => true,
        ]);

        $prodDoc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $prod->id,
            'document_type' => ProductDocument::TYPE_COA,
            'file_name' => 'legacy_only_coa.pdf',
            'file_path' => $prodPath,
            'file_size' => 24,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'shipment_number' => 'SHP-FBT-001',
            'shipment_date' => now(),
            'transporter' => 'Legacy Carrier',
            'lr_number' => 'LR-FBT-001',
            'status' => 'DISPATCHED',
            'proof_document_url' => $lrPath,
        ]);

        return [$doc, $prodDoc, $shipment];
    });

    // 1. Enabled: missing private files still resolve via legacy 'public' disk
    expect(resolveStorageDiskForFile($docPath))->toBe('public');
    $this->actingAs($user)->get(route('documents.preview', $doc->id))->assertOk();
    $this->actingAs($user)->get(route('shipments.lr-preview', $shipment->id))->assertOk();
    $this->actingAs($user)->get(route('products.documents.preview', ['productId' => $prod->id, 'docId' => $prodDoc->id]))->assertOk();

    // 2. Disabled: private document resolution MUST NOT fall back to 'public'
    Config::set('filesystems.legacy_public_fallback', false);

    expect(resolveStorageDiskForFile($docPath))->toBe('local');
    expect(resolveStorageDiskForFile($prodPath))->toBe('local');
    expect(resolveStorageDiskForFile($lrPath))->toBe('local');

    $this->actingAs($user)->get(route('documents.preview', $doc->id))->assertStatus(404);
    $this->actingAs($user)->get(route('documents.download', $doc->id))->assertStatus(404);
    $this->actingAs($user)->get(route('shipments.lr-preview', $shipment->id))->assertStatus(404);
    $this->actingAs($user)->get(route('products.documents.preview', ['productId' => $prod->id, 'docId' => $prodDoc->id]))->assertStatus(404);
    $this->actingAs($user)->get(route('products.documents.download', ['productId' => $prod->id, 'docId' => $prodDoc->id]))->assertStatus(404);

    // 3. Tenant branding logo delivery remains functional regardless of legacy_public_fallback
    expect(resolvePublicAssetStorageDisk($logoPath))->toBe('public');
    $this->get(route('tenants.logo', ['tenant' => $tenant->id]))->assertOk();

    Storage::fake('b2');
    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    expect(resolvePublicAssetStorageDisk($logoPath))->toBe('public');
    $this->get(route('tenants.logo', ['tenant' => $tenant->id]))->assertOk();
});
