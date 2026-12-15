<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseMigrationPreflight extends Command
{
    /**
     * @var list<string>
     */
    private const PENDING_MIGRATIONS = [
        '2026_12_01_000001_add_tenant_isolation_to_subordinate_tables_and_scope_uniques',
        '2026_12_05_000001_harden_database_integrity_constraints_and_indexes',
        '2026_12_06_000001_add_missing_workflow_columns_phase24',
    ];

    /**
     * @var array<string, array{table: string, pk: string}>
     */
    private const NOTIFICATION_ENTITY_MAP = [
        'CUSTOMER' => ['table' => 'customers', 'pk' => 'id'],
        'INVOICE' => ['table' => 'invoices', 'pk' => 'id'],
        'SALES_ORDER' => ['table' => 'sales_orders', 'pk' => 'id'],
        'ORDER' => ['table' => 'sales_orders', 'pk' => 'id'],
        'SHIPMENT' => ['table' => 'commercial_shipments', 'pk' => 'id'],
        'COMMERCIAL_SHIPMENT' => ['table' => 'commercial_shipments', 'pk' => 'id'],
        'SAMPLE' => ['table' => 'samples', 'pk' => 'id'],
        'QUOTATION' => ['table' => 'quotations', 'pk' => 'id'],
        'LEAD' => ['table' => 'leads', 'pk' => 'id'],
        'PRODUCT' => ['table' => 'products', 'pk' => 'id'],
        'CREDIT_DEBIT_NOTE' => ['table' => 'credit_debit_notes', 'pk' => 'id'],
        'PURCHASE_ORDER' => ['table' => 'purchase_orders', 'pk' => 'id'],
    ];

    protected $signature = 'erp:migration-preflight
                            {--json : Output machine-readable JSON preflight report (credential-free)}
                            {--fail-on-unowned-notifications : Exit non-zero if any notification rows lack authoritative tenant ownership}';

    protected $description = 'Read-only database migration preflight: checks schema version, orphans, duplicates, cross-tenant links, and notification ownership without modifying rows';

    public function handle(): int
    {
        $driver = DB::connection()->getDriverName();
        $databaseName = (string) DB::connection()->getDatabaseName();
        $dbVersion = $this->resolveDatabaseVersion($driver);

        $migrations = $this->inspectMigrations();
        $rowCounts = $this->inspectTableCounts();
        $orphans = $this->inspectOrphans();
        $crossTenant = $this->inspectCrossTenantReferences();
        $duplicates = $this->inspectDuplicates();
        $notifications = $this->inspectNotifications();

        $totalOrphans = array_sum(array_column($orphans, 'count'));
        $totalCrossTenant = array_sum(array_column($crossTenant, 'count'));
        $totalDuplicates = array_sum(array_column($duplicates, 'duplicate_groups'));

        $failOnNotifications = (bool) $this->option('fail-on-unowned-notifications');
        $notificationBlocker = $failOnNotifications && $notifications['unknown_ownership'] > 0;

        $passed = $totalOrphans === 0 && $totalCrossTenant === 0 && $totalDuplicates === 0 && ! $notificationBlocker;

        $payload = [
            'database' => [
                'driver' => $driver,
                'name' => $databaseName,
                'version' => $dbVersion,
            ],
            'migrations' => $migrations,
            'table_counts' => $rowCounts,
            'orphans' => $orphans,
            'cross_tenant_mismatches' => $crossTenant,
            'duplicate_uniques' => $duplicates,
            'notifications' => $notifications,
            'summary' => [
                'total_orphans' => $totalOrphans,
                'total_cross_tenant_mismatches' => $totalCrossTenant,
                'total_duplicate_groups' => $totalDuplicates,
                'status' => $passed ? 'PASS' : 'BLOCKED',
            ],
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        $this->info('======================================================');
        $this->info('  Vertix ERP — Read-Only Database Migration Preflight');
        $this->info('======================================================');
        $this->line("Database   : {$driver} / {$databaseName} (version {$dbVersion})");
        $this->line('Migrations : '.$migrations['applied_count'].' applied, '.$migrations['pending_target_count'].' target pending');

        foreach ($migrations['target_status'] as $name => $state) {
            $this->line("  - {$name}: {$state}");
        }

        $this->newLine();
        $this->table(
            ['Check Category', 'Findings', 'Status'],
            [
                ['Orphan Foreign Key References', (string) $totalOrphans, $totalOrphans === 0 ? 'PASS' : 'BLOCKED'],
                ['Cross-Tenant Parent/Child Links', (string) $totalCrossTenant, $totalCrossTenant === 0 ? 'PASS' : 'BLOCKED'],
                ['Duplicate Tenant-Scoped Uniques', (string) $totalDuplicates, $totalDuplicates === 0 ? 'PASS' : 'BLOCKED'],
                [
                    'Notifications (Total / Authoritative / Unknown)',
                    "{$notifications['total']} / {$notifications['authoritative_matches']} / {$notifications['unknown_ownership']}",
                    $notificationBlocker ? 'BLOCKED' : 'INFO (Unowned Fail-Closed NULL)',
                ],
            ]
        );

        foreach (array_merge($orphans, $crossTenant) as $issue) {
            if ($issue['count'] > 0) {
                $this->error("BLOCKER [{$issue['check']}]: {$issue['count']} violation(s)");
            }
        }

        foreach ($duplicates as $dup) {
            if ($dup['duplicate_groups'] > 0) {
                $this->error("BLOCKER [{$dup['check']}]: {$dup['duplicate_groups']} duplicate key group(s)");
            }
        }

        if ($passed) {
            $this->info('✓ Read-only preflight passed with zero structural migration blockers.');
        } else {
            $this->error('✗ Read-only preflight detected migration blockers. Resolve or restore isolated clone before executing migrations.');
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    private function resolveDatabaseVersion(string $driver): string
    {
        try {
            if ($driver === 'sqlite') {
                $row = DB::selectOne('SELECT sqlite_version() AS ver');
            } else {
                $row = DB::selectOne('SELECT VERSION() AS ver');
            }

            return (string) ($row->ver ?? 'unknown');
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /**
     * @return array{applied_count: int, pending_target_count: int, target_status: array<string, string>}
     */
    private function inspectMigrations(): array
    {
        $applied = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        $targetStatus = [];
        $pendingCount = 0;

        foreach (self::PENDING_MIGRATIONS as $migration) {
            $isApplied = in_array($migration, $applied, true);
            $targetStatus[$migration] = $isApplied ? 'Ran' : 'Pending';
            if (! $isApplied) {
                $pendingCount++;
            }
        }

        return [
            'applied_count' => count($applied),
            'pending_target_count' => $pendingCount,
            'target_status' => $targetStatus,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function inspectTableCounts(): array
    {
        $tables = [
            'tenants',
            'users',
            'customers',
            'vendors',
            'products',
            'quotations',
            'samples',
            'sales_orders',
            'sales_order_items',
            'commercial_shipments',
            'commercial_shipment_items',
            'invoices',
            'invoice_items',
            'credit_debit_notes',
            'payment_receipts',
            'purchase_orders',
            'business_documents',
            'product_documents',
            'notifications',
        ];

        $counts = [];
        foreach ($tables as $tbl) {
            if (Schema::hasTable($tbl)) {
                $counts[$tbl] = (int) DB::table($tbl)->count();
            }
        }

        return $counts;
    }

    /**
     * @return list<array{check: string, count: int}>
     */
    private function inspectOrphans(): array
    {
        $pairs = [
            ['check' => 'contacts.customer_id -> customers.id', 'child' => 'contacts', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'ai_insights.customer_id -> customers.id', 'child' => 'ai_insights', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'courier_shipments.sample_id -> samples.id', 'child' => 'courier_shipments', 'col' => 'sample_id', 'parent' => 'samples', 'ref' => 'id'],
            ['check' => 'document_versions.document_id -> business_documents.id', 'child' => 'document_versions', 'col' => 'document_id', 'parent' => 'business_documents', 'ref' => 'id'],
            ['check' => 'sales_orders.customer_id -> customers.id', 'child' => 'sales_orders', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'invoices.customer_id -> customers.id', 'child' => 'invoices', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'payment_receipts.customer_id -> customers.id', 'child' => 'payment_receipts', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'payment_receipts.invoice_id -> invoices.id', 'child' => 'payment_receipts', 'col' => 'invoice_id', 'parent' => 'invoices', 'ref' => 'id'],
            ['check' => 'commercial_shipments.sales_order_id -> sales_orders.id', 'child' => 'commercial_shipments', 'col' => 'sales_order_id', 'parent' => 'sales_orders', 'ref' => 'id'],
            ['check' => 'commercial_shipment_items.sales_order_item_id -> sales_order_items.id', 'child' => 'commercial_shipment_items', 'col' => 'sales_order_item_id', 'parent' => 'sales_order_items', 'ref' => 'id'],
            ['check' => 'sales_order_items.product_id -> products.id', 'child' => 'sales_order_items', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'invoice_items.product_id -> products.id', 'child' => 'invoice_items', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'quotation_items.product_id -> products.id', 'child' => 'quotation_items', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'samples.product_id -> products.id', 'child' => 'samples', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'production_batches.product_id -> products.id', 'child' => 'production_batches', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'product_documents.product_id -> products.id', 'child' => 'product_documents', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'product_document_shares.product_id -> products.id', 'child' => 'product_document_shares', 'col' => 'product_id', 'parent' => 'products', 'ref' => 'id'],
            ['check' => 'credit_debit_notes.customer_id -> customers.id', 'child' => 'credit_debit_notes', 'col' => 'customer_id', 'parent' => 'customers', 'ref' => 'id'],
            ['check' => 'credit_debit_notes.invoice_id -> invoices.id', 'child' => 'credit_debit_notes', 'col' => 'invoice_id', 'parent' => 'invoices', 'ref' => 'id'],
            ['check' => 'purchase_orders.vendor_id -> vendors.id', 'child' => 'purchase_orders', 'col' => 'vendor_id', 'parent' => 'vendors', 'ref' => 'id'],
        ];

        $results = [];
        foreach ($pairs as $pair) {
            if (! Schema::hasTable($pair['child']) || ! Schema::hasTable($pair['parent']) || ! Schema::hasColumn($pair['child'], $pair['col'])) {
                continue;
            }

            $count = DB::table($pair['child'].' as c')
                ->leftJoin($pair['parent'].' as p', 'p.'.$pair['ref'], '=', 'c.'.$pair['col'])
                ->whereNotNull('c.'.$pair['col'])
                ->whereNull('p.'.$pair['ref'])
                ->count();

            $results[] = [
                'check' => $pair['check'],
                'count' => (int) $count,
            ];
        }

        return $results;
    }

    /**
     * @return list<array{check: string, count: int}>
     */
    private function inspectCrossTenantReferences(): array
    {
        $pairs = [
            ['check' => 'sales_orders.tenant_id == customers.tenant_id', 'child' => 'sales_orders', 'col' => 'customer_id', 'parent' => 'customers'],
            ['check' => 'invoices.tenant_id == customers.tenant_id', 'child' => 'invoices', 'col' => 'customer_id', 'parent' => 'customers'],
            ['check' => 'payment_receipts.tenant_id == invoices.tenant_id', 'child' => 'payment_receipts', 'col' => 'invoice_id', 'parent' => 'invoices'],
            ['check' => 'commercial_shipments.tenant_id == sales_orders.tenant_id', 'child' => 'commercial_shipments', 'col' => 'sales_order_id', 'parent' => 'sales_orders'],
            ['check' => 'credit_debit_notes.tenant_id == customers.tenant_id', 'child' => 'credit_debit_notes', 'col' => 'customer_id', 'parent' => 'customers'],
            ['check' => 'purchase_orders.tenant_id == vendors.tenant_id', 'child' => 'purchase_orders', 'col' => 'vendor_id', 'parent' => 'vendors'],
            ['check' => 'product_documents.tenant_id == products.tenant_id', 'child' => 'product_documents', 'col' => 'product_id', 'parent' => 'products'],
        ];

        $results = [];
        foreach ($pairs as $pair) {
            if (
                ! Schema::hasTable($pair['child']) || ! Schema::hasTable($pair['parent'])
                || ! Schema::hasColumn($pair['child'], 'tenant_id') || ! Schema::hasColumn($pair['parent'], 'tenant_id')
                || ! Schema::hasColumn($pair['child'], $pair['col'])
            ) {
                continue;
            }

            $count = DB::table($pair['child'].' as c')
                ->join($pair['parent'].' as p', 'p.id', '=', 'c.'.$pair['col'])
                ->whereNotNull('c.tenant_id')
                ->whereNotNull('p.tenant_id')
                ->whereColumn('c.tenant_id', '!=', 'p.tenant_id')
                ->count();

            $results[] = [
                'check' => $pair['check'],
                'count' => (int) $count,
            ];
        }

        return $results;
    }

    /**
     * @return list<array{check: string, duplicate_groups: int}>
     */
    private function inspectDuplicates(): array
    {
        $uniques = [
            ['check' => 'commercial_shipments (tenant_id, lr_number)', 'table' => 'commercial_shipments', 'cols' => ['tenant_id', 'lr_number'], 'non_null' => 'lr_number'],
            ['check' => 'samples (tenant_id, awb_number)', 'table' => 'samples', 'cols' => ['tenant_id', 'awb_number'], 'non_null' => 'awb_number'],
            ['check' => 'credit_debit_notes (tenant_id, note_number)', 'table' => 'credit_debit_notes', 'cols' => ['tenant_id', 'note_number'], 'non_null' => 'note_number'],
            ['check' => 'purchase_orders (tenant_id, po_number)', 'table' => 'purchase_orders', 'cols' => ['tenant_id', 'po_number'], 'non_null' => 'po_number'],
            ['check' => 'vendors (tenant_id, vendor_code)', 'table' => 'vendors', 'cols' => ['tenant_id', 'vendor_code'], 'non_null' => 'vendor_code'],
            ['check' => 'invoices (tenant_id, invoice_number)', 'table' => 'invoices', 'cols' => ['tenant_id', 'invoice_number'], 'non_null' => 'invoice_number'],
            ['check' => 'customers (tenant_id, customer_code)', 'table' => 'customers', 'cols' => ['tenant_id', 'customer_code'], 'non_null' => 'customer_code'],
        ];

        $results = [];
        foreach ($uniques as $u) {
            if (! Schema::hasTable($u['table']) || ! Schema::hasColumn($u['table'], 'tenant_id') || ! Schema::hasColumn($u['table'], $u['non_null'])) {
                continue;
            }

            $dupGroups = DB::table($u['table'])
                ->select($u['cols'])
                ->whereNotNull($u['non_null'])
                ->groupBy($u['cols'])
                ->havingRaw('COUNT(*) > 1')
                ->get()
                ->count();

            $results[] = [
                'check' => $u['check'],
                'duplicate_groups' => (int) $dupGroups,
            ];
        }

        return $results;
    }

    /**
     * @return array{total: int, has_tenant_column: bool, null_tenant_count: int, authoritative_matches: int, unknown_ownership: int, categories: array<string, int>}
     */
    private function inspectNotifications(): array
    {
        if (! Schema::hasTable('notifications')) {
            return [
                'total' => 0,
                'has_tenant_column' => false,
                'null_tenant_count' => 0,
                'authoritative_matches' => 0,
                'unknown_ownership' => 0,
                'categories' => [],
            ];
        }

        $total = (int) DB::table('notifications')->count();
        $hasTenantColumn = Schema::hasColumn('notifications', 'tenant_id');
        $nullTenantCount = $hasTenantColumn
            ? (int) DB::table('notifications')->whereNull('tenant_id')->count()
            : $total;

        $categoryRows = Schema::hasColumn('notifications', 'category')
            ? DB::table('notifications')->selectRaw('category, COUNT(*) as cnt')->groupBy('category')->get()
            : collect();

        $categories = [];
        foreach ($categoryRows as $r) {
            $categories[(string) ($r->category ?? 'UNKNOWN')] = (int) $r->cnt;
        }

        $authoritative = 0;
        if (Schema::hasColumn('notifications', 'entity_type') && Schema::hasColumn('notifications', 'entity_id')) {
            $candidates = DB::table('notifications')
                ->select(['id', 'entity_type', 'entity_id'])
                ->when($hasTenantColumn, fn ($q) => $q->whereNull('tenant_id'))
                ->whereNotNull('entity_type')
                ->whereNotNull('entity_id')
                ->get();

            foreach ($candidates as $row) {
                $key = strtoupper(trim((string) $row->entity_type));
                if (! isset(self::NOTIFICATION_ENTITY_MAP[$key])) {
                    continue;
                }
                $map = self::NOTIFICATION_ENTITY_MAP[$key];
                if (! Schema::hasTable($map['table']) || ! Schema::hasColumn($map['table'], 'tenant_id')) {
                    continue;
                }
                $parentTenant = DB::table($map['table'])->where($map['pk'], $row->entity_id)->value('tenant_id');
                if ($parentTenant !== null) {
                    $authoritative++;
                }
            }
        }

        $unknown = max(0, $nullTenantCount - $authoritative);

        return [
            'total' => $total,
            'has_tenant_column' => $hasTenantColumn,
            'null_tenant_count' => $nullTenantCount,
            'authoritative_matches' => $authoritative,
            'unknown_ownership' => $unknown,
            'categories' => $categories,
        ];
    }
}
