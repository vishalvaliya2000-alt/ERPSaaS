<?php

use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function p212Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase212 Org {$suffix}",
        'slug' => 'p212-'.strtolower($suffix).'-'.Str::lower(Str::random(5)),
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'invoice_prefix' => 'P212-INV',
        'quotation_prefix' => 'P212-QUO',
        'po_prefix' => 'P212-PO',
        'shipment_prefix' => 'P212-SHP',
        'is_active' => true,
    ]);
}

test('erp:migration-preflight detects orphan foreign keys without mutating rows', function () {
    $tenant = p212Tenant('Orphan');
    $beforeOrders = DB::table('sales_orders')->count();

    Schema::disableForeignKeyConstraints();
    try {
        DB::table('sales_orders')->insert([
            'tenant_id' => $tenant->id,
            'customer_id' => 99999999,
            'order_number' => 'SO-ORPHAN-P212',
            'po_number' => 'PO-ORPHAN-P212',
            'order_date' => now()->toDateString(),
            'total_amount' => 2500,
            'status' => 'PENDING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('erp:migration-preflight', ['--json' => true]);
        expect($exitCode)->toBe(1);

        $report = json_decode(Artisan::output(), true);
        expect($report['summary']['status'])->toBe('BLOCKED');
        expect($report['summary']['total_orphans'])->toBeGreaterThanOrEqual(1);
        expect(DB::table('sales_orders')->count())->toBe($beforeOrders + 1);
    } finally {
        DB::table('sales_orders')->where('order_number', 'SO-ORPHAN-P212')->delete();
        Schema::enableForeignKeyConstraints();
    }
});

test('erp:migration-preflight detects duplicate tenant-scoped identifiers on pre-migration schema cleanly', function () {
    $originalDefault = Config::get('database.default');
    $connName = 'p212_dup_rehearsal';

    Config::set("database.connections.{$connName}", [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ]);

    DB::purge($connName);
    DB::setDefaultConnection($connName);

    try {
        Schema::connection($connName)->create('migrations', function ($table) {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });

        Schema::connection($connName)->create('vendors', function ($table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('vendor_code');
            $table->string('company_name');
        });

        DB::connection($connName)->table('vendors')->insert([
            ['tenant_id' => 7, 'vendor_code' => 'VND-DUP-001', 'company_name' => 'Duplicate Alpha'],
            ['tenant_id' => 7, 'vendor_code' => 'VND-DUP-001', 'company_name' => 'Duplicate Beta'],
            ['tenant_id' => 8, 'vendor_code' => 'VND-DUP-001', 'company_name' => 'Other Tenant Clean'],
        ]);

        $exitCode = Artisan::call('erp:migration-preflight', ['--json' => true]);
        expect($exitCode)->toBe(1);

        $report = json_decode(Artisan::output(), true);
        expect($report['summary']['status'])->toBe('BLOCKED');
        expect($report['summary']['total_duplicate_groups'])->toBe(1);
        expect($report['migrations']['pending_target_count'])->toBe(3);

        // Must never delete or alter duplicate rows automatically
        expect(DB::connection($connName)->table('vendors')->count())->toBe(3);
    } finally {
        DB::purge($connName);
        DB::setDefaultConnection($originalDefault);
    }
});

test('storage:migrate-to-b2 preserves source files on conflict, honors dry-run, and is idempotent', function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::fake('b2');

    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'staging_key');
    Config::set('filesystems.disks.b2.bucket', 'vertix-erp-staging-private');

    // Dry-run must copy nothing and delete nothing
    Storage::disk('public')->put('documents/10/dryrun.pdf', '%PDF-1.4 DRYRUN');
    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --dry-run')
        ->assertExitCode(0);
    expect(Storage::disk('b2')->exists('documents/10/dryrun.pdf'))->toBeFalse();
    expect(Storage::disk('public')->exists('documents/10/dryrun.pdf'))->toBeTrue();

    // First live migration + idempotent re-run
    $this->artisan('storage:migrate-to-b2 --target-disk=b2')
        ->assertExitCode(0);
    expect(Storage::disk('b2')->exists('documents/10/dryrun.pdf'))->toBeTrue();

    $this->artisan('storage:migrate-to-b2 --target-disk=b2')
        ->assertExitCode(0);

    // Duplicate source mismatch between local & public must fail & abort ALL --cleanup deletions
    Storage::disk('local')->put('documents/10/conflict.pdf', '%PDF-1.4 LOCAL_COPY');
    Storage::disk('public')->put('documents/10/conflict.pdf', '%PDF-1.4 PUBLIC_COPY_DIFFERS');

    $this->artisan('storage:migrate-to-b2 --target-disk=b2 --cleanup')
        ->expectsOutputToContain('Duplicate source conflict')
        ->assertExitCode(1);

    expect(Storage::disk('public')->exists('documents/10/conflict.pdf'))->toBeTrue();
    expect(Storage::disk('public')->exists('documents/10/dryrun.pdf'))->toBeTrue();
});

test('phase 2.12 external staging, backup, and smoke-validation templates preserve security guardrails', function () {
    $envExample = file_get_contents(base_path('.env.staging.example'));
    expect($envExample)->toContain('MYSQL_ROOT_PASSWORD=CHANGE_ME_STAGING_MYSQL_ROOT_PASSWORD');
    expect($envExample)->toContain('FILESYSTEM_LEGACY_PUBLIC_FALLBACK=false');

    $nginx = file_get_contents(base_path('docker/nginx-staging.conf.example'));
    expect($nginx)->toContain('server_tokens off;');
    expect($nginx)->toContain('X-Robots-Tag "noindex, nofollow, noarchive"');
    expect($nginx)->toContain('location ~* ^/storage/(documents|shipments_lr|private)/');
    expect($nginx)->toContain('return 403;');

    $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));
    expect($entrypoint)->toContain('upsert_env APP_KEY');
    expect($entrypoint)->toContain('upsert_env DB_PASSWORD');

    $backup = file_get_contents(base_path('ops/backups/backup-database.sh'));
    expect($backup)->toContain('flock -n');
    expect($backup)->toContain('BACKUP_RETENTION_DAYS');

    $cron = file_get_contents(base_path('ops/backups/vertix-erp-backup.cron.example'));
    expect($cron)->toContain('backup-database.sh');

    $smoke = file_get_contents(base_path('ops/staging/smoke-test.sh'));
    expect($smoke)->toContain('${STAGING_BASE_URL}/up');
    expect($smoke)->toContain('/storage/${KNOWN_DOC_REL_PATH}');
    expect($smoke)->toContain('/tenants/${SAMPLE_TENANT_ID}/logo');
    expect($smoke)->not->toContain('DB_PASSWORD');
});
