<?php

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function p211Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase211 Org {$suffix}",
        'slug' => 'p211-'.$suffix.'-'.Str::lower(Str::random(5)),
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'invoice_prefix' => 'P211-INV',
        'quotation_prefix' => 'P211-QUO',
        'po_prefix' => 'P211-PO',
        'shipment_prefix' => 'P211-SHP',
        'is_active' => true,
    ]);
}

test('erp:migration-preflight reports clean status on valid isolated test schema and outputs credential-free json', function () {
    $tenant = p211Tenant('Clean');

    TenantManager::runAsTenant($tenant, function () use ($tenant) {
        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-PRE-1',
            'company_name' => 'Preflight Clean Co',
            'state' => 'Gujarat',
        ]);

        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-PRE-001',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(15),
            'material_subtotal' => 1000,
            'taxable_amount' => 1000,
            'tax_amount' => 50,
            'total_amount' => 1050,
            'amount_received' => 0,
            'balance_due' => 1050,
            'status' => 'ISSUED',
        ]);
    });

    $exitCode = Artisan::call('erp:migration-preflight', ['--json' => true]);
    expect($exitCode)->toBe(0);

    $report = json_decode(Artisan::output(), true);
    expect($report['summary']['status'])->toBe('PASS');
    expect($report['summary']['total_orphans'])->toBe(0);
    expect($report['summary']['total_cross_tenant_mismatches'])->toBe(0);
    expect($report['summary']['total_duplicate_groups'])->toBe(0);
    expect($report['database']['name'])->toBe('saas_erp_test');
    expect($report)->not->toHaveKeys(['password', 'username', 'host']);
});

test('erp:migration-preflight audits notification ownership without mutating rows and enforces strict flag', function () {
    $tenant = p211Tenant('Notify');

    $invoice = TenantManager::runAsTenant($tenant, function () use ($tenant) {
        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-PRE-N1',
            'company_name' => 'Notify Buyer',
        ]);

        return Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-PRE-N01',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(10),
            'material_subtotal' => 500,
            'taxable_amount' => 500,
            'tax_amount' => 25,
            'total_amount' => 525,
            'amount_received' => 0,
            'balance_due' => 525,
            'status' => 'ISSUED',
        ]);
    });

    DB::table('notifications')->insert([
        [
            'tenant_id' => null,
            'category' => 'PAYMENT_ALERT',
            'title' => 'Overdue Invoice',
            'message' => 'Invoice overdue',
            'priority' => 'HIGH',
            'read' => false,
            'entity_type' => 'INVOICE',
            'entity_id' => $invoice->id,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'tenant_id' => null,
            'category' => 'SYSTEM',
            'title' => 'Global Banner',
            'message' => 'Unowned system broadcast',
            'priority' => 'LOW',
            'read' => false,
            'entity_type' => null,
            'entity_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    expect(Artisan::call('erp:migration-preflight', ['--json' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true);
    expect($report['notifications']['total'])->toBe(2);
    expect($report['notifications']['null_tenant_count'])->toBe(2);
    expect($report['notifications']['authoritative_matches'])->toBe(1);
    expect($report['notifications']['unknown_ownership'])->toBe(1);

    // Must remain strictly read-only (never guess tenant ownership)
    expect(DB::table('notifications')->whereNull('tenant_id')->count())->toBe(2);

    // Optional strict flag rejects unowned notification rows cleanly
    expect(Artisan::call('erp:migration-preflight', [
        '--json' => true,
        '--fail-on-unowned-notifications' => true,
    ]))->toBe(1);
});

test('erp:migration-preflight detects cross-tenant parent-child mismatches as blocking failures', function () {
    $tenantA = p211Tenant('XTA');
    $tenantB = p211Tenant('XTB');

    $customerB = TenantManager::runAsTenant($tenantB, fn () => Customer::create([
        'tenant_id' => $tenantB->id,
        'customer_code' => 'CUST-XTB-1',
        'company_name' => 'Tenant B Buyer',
    ]));

    // Temporarily disable FK checks on isolated test table only to simulate pre-hardening dirty cross-tenant row
    Schema::disableForeignKeyConstraints();
    try {
        DB::table('sales_orders')->insert([
            'tenant_id' => $tenantA->id,
            'customer_id' => $customerB->id,
            'order_number' => 'SO-DIRTY-XT-1',
            'po_number' => 'PO-DIRTY-XT-1',
            'order_date' => Carbon::today(),
            'total_amount' => 1000,
            'status' => 'PENDING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        expect(Artisan::call('erp:migration-preflight', ['--json' => true]))->toBe(1);
        $report = json_decode(Artisan::output(), true);
        expect($report['summary']['status'])->toBe('BLOCKED');
        expect($report['summary']['total_cross_tenant_mismatches'])->toBeGreaterThanOrEqual(1);
    } finally {
        DB::table('sales_orders')->where('order_number', 'SO-DIRTY-XT-1')->delete();
        Schema::enableForeignKeyConstraints();
    }
});

test('storage:migrate-to-b2 supports connection checks and stores logos privately while streaming via route', function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::fake('b2');

    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.legacy_public_fallback', false);
    Config::set('filesystems.disks.b2.key', null);
    Config::set('filesystems.disks.b2.bucket', null);

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --check-connection')
        ->expectsOutputToContain('credentials missing')
        ->assertExitCode(1);

    Config::set('filesystems.disks.b2.key', 'staging_key');
    Config::set('filesystems.disks.b2.bucket', 'vertix-erp-staging-private');

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --check-connection')
        ->expectsOutputToContain('Connection verified for [b2]')
        ->assertExitCode(0);

    $tenant = p211Tenant('Logo');
    $tenant->update(['logo_url' => 'storage/logos/staging_brand.png']);

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    Storage::disk('public')->put('logos/staging_brand.png', $pngBytes);
    Storage::disk('public')->put('documents/'.$tenant->id.'/confidential.pdf', '%PDF-1.4 SECRET');

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->assertExitCode(0);

    expect(config('filesystems.disks.b2.visibility'))->toBe('private');
    expect(Storage::disk('b2')->exists('logos/staging_brand.png'))->toBeTrue();
    expect(Storage::disk('b2')->exists('documents/'.$tenant->id.'/confidential.pdf'))->toBeTrue();
    expect(Storage::disk('public')->exists('documents/'.$tenant->id.'/confidential.pdf'))->toBeFalse();

    $this->get(route('tenants.logo', ['tenant' => $tenant->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->get('/storage/documents/'.$tenant->id.'/confidential.pdf')
        ->assertForbidden();
});

test('staging deployment templates enforce loopback binding, disabled debug, and safe proxy configuration', function () {
    $envExample = file_get_contents(base_path('.env.staging.example'));
    expect($envExample)->toContain('APP_DEBUG=false');
    expect($envExample)->toContain('FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false');
    expect($envExample)->toContain('SESSION_SECURE_COOKIE=true');
    expect($envExample)->toContain('SESSION_ENCRYPT=true');
    expect($envExample)->toContain('QUEUE_CONNECTION=sync');
    expect($envExample)->not->toContain('TRUSTED_PROXIES=*');

    $compose = file_get_contents(base_path('docker-compose.staging.yml'));
    expect($compose)->toContain('127.0.0.1:8088:80');
    expect($compose)->toContain('APP_DEBUG: "false"');
    expect($compose)->toContain('FILESYSTEM_LEGACY_PUBLIC_FALLBACK: "false"');

    $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));
    expect($entrypoint)->toContain('RUN_DB_MIGRATIONS:-true');
    expect($entrypoint)->toContain('Database migrations skipped');

    $nginx = file_get_contents(base_path('docker/nginx-staging.conf.example'));
    expect($nginx)->toContain('auth_basic');
    expect($nginx)->toContain('ssl_protocols');
    expect($nginx)->toContain('proxy_pass http://127.0.0.1:8088');

    expect(file_exists(base_path('ops/backups/backup-database.sh')))->toBeTrue();
    expect(file_exists(base_path('ops/backups/verify-restore-drill.sh')))->toBeTrue();
});
