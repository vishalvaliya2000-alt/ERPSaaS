<?php

use App\Exports\CustomersExport;
use App\Exports\InvoicesExport;
use App\Exports\ProductsExport;
use App\Exports\SalesOrdersExport;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductDocumentShare;
use App\Models\SalesOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantManager;
use App\Services\WhatsAppSignalCryptoService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

function p28Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase28 Org {$suffix}",
        'slug' => 'p28-'.$suffix.'-'.Str::lower(Str::random(5)),
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'invoice_prefix' => 'P28-INV',
        'quotation_prefix' => 'P28-QUO',
        'po_prefix' => 'P28-PO',
        'shipment_prefix' => 'P28-SHP',
        'is_active' => true,
    ]);
}

function p28User(Tenant $tenant, string $roleName = 'OWNER'): User
{
    $user = User::provision([
        'name' => "{$roleName} P28",
        'email' => strtolower($roleName).'_p28_'.Str::lower(Str::random(6)).'@example.com',
        'password' => Hash::make('Password123!'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => $roleName,
        'is_active' => true,
    ]);

    Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    $user->syncRoles([$roleName]);
    $tenant->users()->syncWithoutDetaching([$user->id => ['role' => $roleName, 'is_default' => true]]);

    return $user;
}

test('SEC-M09: User mass assignment blocks privileged tenant, role, active, and 2FA attributes', function () {
    p28Tenant('base');
    $attackerTenant = p28Tenant('massassign');

    $user = User::create([
        'name' => 'Mass Assign Probe',
        'email' => 'probe_'.Str::lower(Str::random(6)).'@example.com',
        'password' => Hash::make('Password123!'),
        'tenant_id' => $attackerTenant->id,
        'role' => 'OWNER',
        'is_active' => false,
        'two_factor_secret' => 'FORGED_SECRET',
        'two_factor_recovery_codes' => '["FORGED"]',
        'two_factor_confirmed_at' => now(),
    ]);

    $fresh = $user->fresh();
    expect($fresh->tenant_id)->not->toBe($attackerTenant->id);
    expect($fresh->two_factor_secret)->toBeNull();
    expect($fresh->two_factor_recovery_codes)->toBeNull();
    expect($fresh->two_factor_confirmed_at)->toBeNull();
    // DB default 'ADMIN' and default attribute 'is_active = true' apply instead of caller-injected OWNER / false
    expect($fresh->role)->toBe('ADMIN');
    expect($fresh->is_active)->toBeTrue();
});

test('SEC-M04: WhatsAppSignalCryptoService fails closed on missing app key and rejects cross-tenant AAD tampering', function () {
    $tenantA = p28Tenant('crypto-a');
    $tenantB = p28Tenant('crypto-b');

    $encrypted = TenantManager::runAsTenant($tenantA->id, fn () => WhatsAppSignalCryptoService::encrypt(['invoice' => 'INV-01']));

    // Active tenant A decrypts cleanly
    $decrypted = TenantManager::runAsTenant($tenantA->id, fn () => WhatsAppSignalCryptoService::decrypt($encrypted));
    expect($decrypted)->toBe('{"invoice":"INV-01"}');

    // Tenant B must not decrypt Tenant A ciphertext even though envelope carries TENANT_{$tenantA->id}
    $crossTenantDecrypt = TenantManager::runAsTenant($tenantB->id, fn () => WhatsAppSignalCryptoService::decrypt($encrypted));
    expect($crossTenantDecrypt)->toBeNull();

    // Tampered AAD or missing APP_KEY fails closed
    config()->set('app.key', '');
    expect(fn () => WhatsAppSignalCryptoService::encrypt('secret'))->toThrow(RuntimeException::class);
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
});

test('SEC-M06: weak sub-8-character passwords fail on registration, team invite, and password update and remember_token rotates', function () {
    $this->post(route('register'), [
        'company_name' => 'Weak Pass Corp',
        'industry' => 'Spices',
        'name' => 'Tester',
        'email' => 'weakreg_'.Str::lower(Str::random(5)).'@example.com',
        'phone' => '9825012345',
        'password' => 'abc123',
        'password_confirmation' => 'abc123',
    ])->assertSessionHasErrors('password');

    $tenant = p28Tenant('pwpolicy');
    $owner = p28User($tenant, 'OWNER');

    $this->actingAs($owner)->post(route('organization.team.invite'), [
        'first_name' => 'Short',
        'last_name' => 'Pass',
        'email' => 'shortinvite_'.Str::lower(Str::random(5)).'@example.com',
        'role' => 'SALES',
        'password' => 'abc123',
    ])->assertSessionHasErrors('password');

    $oldRemember = 'initial_remember_token_'.Str::random(20);
    $owner->forceFill(['remember_token' => $oldRemember])->save();

    $this->actingAs($owner)->put(route('user-password.update'), [
        'current_password' => 'Password123!',
        'password' => 'NewStrongPass123!',
        'password_confirmation' => 'NewStrongPass123!',
    ])->assertSessionHasNoErrors();

    expect($owner->fresh()->remember_token)->not->toBe($oldRemember);
    expect(Hash::check('NewStrongPass123!', $owner->fresh()->password))->toBeTrue();
});

test('SEC-M02: registration failure with APP_DEBUG=false redacts raw database or system exception details', function () {
    config()->set('app.debug', false);

    // Force an internal DB exception cleanly via a listener on Tenant::creating
    Tenant::creating(function () {
        throw new RuntimeException('SQLSTATE[42000]: sensitive internal schema detail');
    });

    try {
        $resp = $this->post(route('register'), [
            'company_name' => 'Fail Safe Corp '.Str::random(5),
            'industry' => 'Spices',
            'name' => 'Tester',
            'email' => 'failsafe_'.Str::lower(Str::random(5)).'@example.com',
            'phone' => '9825012345',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);
        $resp->assertSessionHasErrors('email');
        $errorMsg = session('errors')->first('email');
        expect($errorMsg)->not->toContain('SQLSTATE');
        expect($errorMsg)->toContain('Please try again.');
    } finally {
        Tenant::flushEventListeners();
    }
});

test('SEC-L03 & PERF-H07 & SEC-M05: share empty selection denies documents and streaming preview/ZIP uses safe disposition', function () {
    Storage::fake('local');
    $tenant = p28Tenant('sharestream');
    $owner = p28User($tenant, 'OWNER');

    $product = TenantManager::runAsTenant($tenant->id, fn () => Product::create([
        'product_code' => 'P28-SKU',
        'product_name' => 'Streaming Powder',
        'uom' => 'KG',
        'standard_rate' => 150,
    ]));

    $path = "product-media/{$tenant->id}/{$product->id}/docs/sample.pdf";
    Storage::disk('local')->put($path, '%PDF-1.4 synthetic streamed content');

    $doc = TenantManager::runAsTenant($tenant->id, fn () => ProductDocument::create([
        'product_id' => $product->id,
        'document_type' => ProductDocument::TYPE_COA,
        'title' => 'COA File',
        'file_path' => $path,
        'file_name' => 'COA "quoted"; evil.pdf',
        'file_size' => 35,
        'mime_type' => 'application/pdf',
        'is_latest' => true,
    ]));

    // Explicit empty array [] must yield zero docs and reject direct doc download/preview
    $emptyShare = TenantManager::runAsTenant($tenant->id, fn () => ProductDocumentShare::create([
        'tenant_id' => $tenant->id,
        'product_id' => $product->id,
        'share_token' => 'empty-sel-'.Str::random(12),
        'title' => 'Empty Selection Share',
        'selected_document_ids' => [],
        'expires_at' => now()->addDay(),
    ]));

    expect($emptyShare->getDocuments())->toHaveCount(0);
    $this->get(route('products.documents.shared.preview', ['shareToken' => $emptyShare->share_token, 'docId' => $doc->id]))
        ->assertStatus(403);
    $this->get(route('products.documents.shared.download', ['shareToken' => $emptyShare->share_token, 'docId' => $doc->id]))
        ->assertStatus(403);

    // Selected share streams inline safely and serves ZIP cleanly
    $validShare = TenantManager::runAsTenant($tenant->id, fn () => ProductDocumentShare::create([
        'tenant_id' => $tenant->id,
        'product_id' => $product->id,
        'share_token' => 'valid-sel-'.Str::random(12),
        'title' => 'Valid Share',
        'selected_document_ids' => [$doc->id],
        'expires_at' => now()->addDay(),
    ]));

    $previewResp = $this->actingAs($owner)->get(route('products.documents.preview', ['productId' => $product->id, 'docId' => $doc->id]));
    $previewResp->assertStatus(200);
    expect($previewResp->headers->get('Content-Disposition'))->toContain('inline');
    expect($previewResp->streamedContent())->toBe('%PDF-1.4 synthetic streamed content');

    $zipResp = $this->get(route('products.documents.shared.download-all', ['shareToken' => $validShare->share_token]));
    $zipResp->assertStatus(200);
    expect($zipResp->headers->get('Content-Disposition'))->toContain('.zip');

    // Unvalidated endpoint checks fixed in API-M01
    $this->actingAs($owner)->getJson(route('documents.check-duplicate', ['type' => 'INVALID_TYPE']))->assertStatus(422);
    $this->actingAs($owner)->postJson(route('products.photos.reorder', $product->id), ['photo_ids' => []])->assertStatus(422);
    $this->actingAs($owner)->getJson(route('dashboard.analytics', ['period' => 'invalid_period']))->assertStatus(422);
});

test('FUNC-M02: CreditDebitNote index filters by customer_id and Invoices page initializes search query from ?q=', function () {
    $tenant = p28Tenant('cdnfilter');
    $owner = p28User($tenant, 'OWNER');

    [$custA, $custB, $invA, $invB] = TenantManager::runAsTenant($tenant->id, function () {
        $cA = Customer::create(['customer_code' => 'C28-A', 'company_name' => 'Alpha Foods', 'state' => 'Gujarat']);
        $cB = Customer::create(['customer_code' => 'C28-B', 'company_name' => 'Beta Exports', 'state' => 'Gujarat']);
        $soA = SalesOrder::create(['customer_id' => $cA->id, 'order_number' => 'P28-SO-A', 'order_date' => now(), 'subtotal' => 1000, 'tax_amount' => 50, 'total_amount' => 1050, 'status' => 'CONFIRMED']);
        $soB = SalesOrder::create(['customer_id' => $cB->id, 'order_number' => 'P28-SO-B', 'order_date' => now(), 'subtotal' => 2000, 'tax_amount' => 100, 'total_amount' => 2100, 'status' => 'CONFIRMED']);
        $iA = Invoice::create(['customer_id' => $cA->id, 'sales_order_id' => $soA->id, 'invoice_number' => 'P28-INV-101', 'invoice_date' => now(), 'due_date' => now()->addDays(15), 'subtotal' => 1000, 'tax_amount' => 50, 'total_amount' => 1050, 'amount_received' => 0, 'balance_due' => 1050, 'status' => 'PENDING']);
        $iB = Invoice::create(['customer_id' => $cB->id, 'sales_order_id' => $soB->id, 'invoice_number' => 'P28-INV-202', 'invoice_date' => now(), 'due_date' => now()->addDays(15), 'subtotal' => 2000, 'tax_amount' => 100, 'total_amount' => 2100, 'amount_received' => 0, 'balance_due' => 2100, 'status' => 'PENDING']);

        CreditDebitNote::create([
            'note_number' => 'CN-28-A',
            'note_type' => CreditDebitNote::TYPE_CREDIT,
            'customer_id' => $cA->id,
            'invoice_id' => $iA->id,
            'note_date' => now(),
            'reason' => 'Alpha adjustment',
            'subtotal' => 100,
            'tax_amount' => 5,
            'total_amount' => 105,
            'status' => CreditDebitNote::STATUS_ACTIVE,
        ]);
        CreditDebitNote::create([
            'note_number' => 'CN-28-B',
            'note_type' => CreditDebitNote::TYPE_CREDIT,
            'customer_id' => $cB->id,
            'invoice_id' => $iB->id,
            'note_date' => now(),
            'reason' => 'Beta adjustment',
            'subtotal' => 200,
            'tax_amount' => 10,
            'total_amount' => 210,
            'status' => CreditDebitNote::STATUS_ACTIVE,
        ]);

        return [$cA, $cB, $iA, $iB];
    });

    $filtered = $this->actingAs($owner)->get(route('credit-debit-notes.index', ['customer_id' => $custA->id]));
    $filtered->assertOk()->assertSee('CN-28-A')->assertDontSee('CN-28-B');

    $invSearch = $this->actingAs($owner)->get(route('invoices.index', ['q' => $invB->invoice_number]));
    $invSearch->assertOk()->assertSee("searchQuery: 'P28-INV-202'", false);
});

test('PERF-H07 & API-L02 & SEC-L02: Excel exports chunk via FromQuery, scheduler sets withoutOverlapping, and no bare target=_blank links remain', function () {
    foreach ([CustomersExport::class, ProductsExport::class, SalesOrdersExport::class, InvoicesExport::class] as $exportClass) {
        $export = new $exportClass;
        expect($export->chunkSize())->toBe(500);
    }

    $events = collect(app(Schedule::class)->events())->keyBy(fn ($e) => $e->command);
    $dailyAction = $events->first(fn ($e) => str_contains((string) $e->command, 'erp:generate-daily-actions'));
    $dailyDigest = $events->first(fn ($e) => str_contains((string) $e->command, 'erp:send-daily-digest'));
    expect($dailyAction)->not->toBeNull();
    expect($dailyDigest)->not->toBeNull();
    expect($dailyAction->withoutOverlapping)->toBeTrue();
    expect($dailyDigest->withoutOverlapping)->toBeTrue();

    // Verify all Blade views include noopener on target="_blank" links
    $viewFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));
    foreach ($viewFiles as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $lines = file($file->getPathname());
        foreach ($lines as $idx => $line) {
            if (str_contains($line, 'target="_blank"')) {
                expect(str_contains($line, 'noopener'))->toBeTrue(
                    "Missing rel=\"noopener noreferrer\" in {$file->getPathname()} line ".($idx + 1)
                );
            }
        }
    }
});
