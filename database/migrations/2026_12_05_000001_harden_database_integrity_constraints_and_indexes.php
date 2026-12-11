<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables carrying a tenant_id foreign key referencing tenants(id).
     * Map of table => delete rule ('restrict' for domain data, 'set null' for nullable system/user links).
     *
     * @var array<string, string>
     */
    private array $tenantOwnedTables = [
        'customers' => 'restrict',
        'contacts' => 'restrict',
        'product_categories' => 'restrict',
        'products' => 'restrict',
        'leads' => 'restrict',
        'samples' => 'restrict',
        'courier_shipments' => 'restrict',
        'sales_orders' => 'restrict',
        'sales_order_items' => 'restrict',
        'commercial_shipments' => 'restrict',
        'commercial_shipment_items' => 'restrict',
        'invoices' => 'restrict',
        'invoice_items' => 'restrict',
        'payment_receipts' => 'restrict',
        'quotations' => 'restrict',
        'quotation_items' => 'restrict',
        'followup_tasks' => 'restrict',
        'inventory_stocks' => 'restrict',
        'production_batches' => 'restrict',
        'activity_logs' => 'restrict',
        'ai_insights' => 'restrict',
        'notifications' => 'set null',
        'document_versions' => 'restrict',
        'transporters' => 'restrict',
        'vendors' => 'restrict',
        'bank_accounts' => 'restrict',
        'credit_debit_notes' => 'restrict',
        'credit_debit_note_items' => 'restrict',
        'purchase_orders' => 'restrict',
        'purchase_order_items' => 'restrict',
        'business_documents' => 'restrict',
        'product_documents' => 'restrict',
        'product_document_shares' => 'restrict',
    ];

    /**
     * Master-to-ledger foreign keys to harden from CASCADE to RESTRICT so deleting
     * parent masters never silently destroys historical commercial or financial records.
     *
     * @var array<int, array{table: string, column: string, references: string, on: string, name: string}>
     */
    private array $cascadeToRestrictFks = [
        ['table' => 'sales_orders', 'column' => 'customer_id', 'references' => 'id', 'on' => 'customers', 'name' => 'sales_orders_customer_id_foreign'],
        ['table' => 'invoices', 'column' => 'customer_id', 'references' => 'id', 'on' => 'customers', 'name' => 'invoices_customer_id_foreign'],
        ['table' => 'payment_receipts', 'column' => 'customer_id', 'references' => 'id', 'on' => 'customers', 'name' => 'payment_receipts_customer_id_foreign'],
        ['table' => 'payment_receipts', 'column' => 'invoice_id', 'references' => 'id', 'on' => 'invoices', 'name' => 'payment_receipts_invoice_id_foreign'],
        ['table' => 'commercial_shipments', 'column' => 'sales_order_id', 'references' => 'id', 'on' => 'sales_orders', 'name' => 'commercial_shipments_sales_order_id_foreign'],
        ['table' => 'commercial_shipment_items', 'column' => 'sales_order_item_id', 'references' => 'id', 'on' => 'sales_order_items', 'name' => 'commercial_shipment_items_sales_order_item_id_foreign'],
        ['table' => 'sales_order_items', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'sales_order_items_product_id_foreign'],
        ['table' => 'invoice_items', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'invoice_items_product_id_foreign'],
        ['table' => 'quotation_items', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'quotation_items_product_id_foreign'],
        ['table' => 'samples', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'samples_product_id_foreign'],
        ['table' => 'production_batches', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'production_batches_product_id_foreign'],
        ['table' => 'product_documents', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'product_documents_product_id_foreign'],
        ['table' => 'product_document_shares', 'column' => 'product_id', 'references' => 'id', 'on' => 'products', 'name' => 'product_document_shares_product_id_foreign'],
        ['table' => 'sales_order_revisions', 'column' => 'sales_order_id', 'references' => 'id', 'on' => 'sales_orders', 'name' => 'sales_order_revisions_sales_order_id_foreign'],
        ['table' => 'sales_order_revisions', 'column' => 'tenant_id', 'references' => 'id', 'on' => 'tenants', 'name' => 'sales_order_revisions_tenant_id_foreign'],
    ];

    /**
     * Composite indexes to speed up tenant-scoped dashboard, ledger, and statement queries.
     *
     * @var array<int, array{table: string, columns: array<int, string>, name: string}>
     */
    private array $compositeIndexes = [
        ['table' => 'invoices', 'columns' => ['tenant_id', 'status'], 'name' => 'invoices_tenant_id_status_index'],
        ['table' => 'invoices', 'columns' => ['tenant_id', 'due_date'], 'name' => 'invoices_tenant_id_due_date_index'],
        ['table' => 'invoices', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'invoices_tenant_id_customer_id_index'],
        ['table' => 'invoices', 'columns' => ['tenant_id', 'sales_order_id'], 'name' => 'invoices_tenant_id_sales_order_id_index'],
        ['table' => 'sales_orders', 'columns' => ['tenant_id', 'status'], 'name' => 'sales_orders_tenant_id_status_index'],
        ['table' => 'sales_orders', 'columns' => ['tenant_id', 'order_date'], 'name' => 'sales_orders_tenant_id_order_date_index'],
        ['table' => 'sales_orders', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'sales_orders_tenant_id_customer_id_index'],
        ['table' => 'commercial_shipments', 'columns' => ['tenant_id', 'status'], 'name' => 'commercial_shipments_tenant_id_status_index'],
        ['table' => 'commercial_shipments', 'columns' => ['tenant_id', 'shipment_date'], 'name' => 'commercial_shipments_tenant_id_shipment_date_index'],
        ['table' => 'commercial_shipments', 'columns' => ['tenant_id', 'sales_order_id'], 'name' => 'commercial_shipments_tenant_id_sales_order_id_index'],
        ['table' => 'payment_receipts', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'payment_receipts_tenant_id_customer_id_index'],
        ['table' => 'payment_receipts', 'columns' => ['tenant_id', 'invoice_id'], 'name' => 'payment_receipts_tenant_id_invoice_id_index'],
        ['table' => 'payment_receipts', 'columns' => ['tenant_id', 'sales_order_id'], 'name' => 'payment_receipts_tenant_id_sales_order_id_index'],
        ['table' => 'payment_receipts', 'columns' => ['tenant_id', 'receipt_date'], 'name' => 'payment_receipts_tenant_id_receipt_date_index'],
        ['table' => 'followup_tasks', 'columns' => ['tenant_id', 'status', 'due_date'], 'name' => 'followup_tasks_tenant_id_status_due_date_index'],
        ['table' => 'followup_tasks', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'followup_tasks_tenant_id_customer_id_index'],
        ['table' => 'activity_logs', 'columns' => ['tenant_id', 'customer_id', 'occurred_at'], 'name' => 'activity_logs_tenant_id_customer_id_occurred_at_index'],
        ['table' => 'quotations', 'columns' => ['tenant_id', 'status'], 'name' => 'quotations_tenant_id_status_index'],
        ['table' => 'quotations', 'columns' => ['tenant_id', 'customer_id'], 'name' => 'quotations_tenant_id_customer_id_index'],
        ['table' => 'production_batches', 'columns' => ['tenant_id', 'product_id', 'production_date'], 'name' => 'production_batches_tenant_id_product_id_date_index'],
    ];

    public function up(): void
    {
        // Fail closed before any non-transactional MySQL DDL if orphans or duplicates exist.
        $this->assertNoOrphansBeforeFk();
        $this->assertNoDuplicatesBeforeUnique('credit_debit_notes', ['tenant_id', 'note_number']);
        $this->assertNoDuplicatesBeforeUnique('purchase_orders', ['tenant_id', 'po_number']);
        $this->assertNoDuplicatesBeforeUnique('vendors', ['tenant_id', 'vendor_code']);

        // 1. Add missing business-relationship FKs (DB-C03)
        if (Schema::hasTable('credit_debit_notes')) {
            Schema::table('credit_debit_notes', function (Blueprint $table) {
                $this->ensureForeign($table, 'credit_debit_notes', 'customer_id', 'id', 'customers', 'restrict', 'credit_debit_notes_customer_id_foreign');
                $this->ensureForeign($table, 'credit_debit_notes', 'invoice_id', 'id', 'invoices', 'restrict', 'credit_debit_notes_invoice_id_foreign');
                $this->ensureForeign($table, 'credit_debit_notes', 'created_by_user_id', 'id', 'users', 'set null', 'credit_debit_notes_created_by_user_id_foreign');
            });
        }

        if (Schema::hasTable('credit_debit_note_items')) {
            Schema::table('credit_debit_note_items', function (Blueprint $table) {
                $this->ensureForeign($table, 'credit_debit_note_items', 'invoice_item_id', 'id', 'invoice_items', 'set null', 'credit_debit_note_items_invoice_item_id_foreign');
                $this->ensureForeign($table, 'credit_debit_note_items', 'product_id', 'id', 'products', 'restrict', 'credit_debit_note_items_product_id_foreign');
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $this->ensureForeign($table, 'purchase_orders', 'vendor_id', 'id', 'vendors', 'restrict', 'purchase_orders_vendor_id_foreign');
            });
        }

        if (Schema::hasTable('purchase_order_items')) {
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $this->ensureForeign($table, 'purchase_order_items', 'purchase_order_id', 'id', 'purchase_orders', 'cascade', 'purchase_order_items_purchase_order_id_foreign');
            });
        }

        // 2. Harden destructive CASCADE FKs on master->ledger links to RESTRICT (DB-C04)
        foreach ($this->cascadeToRestrictFks as $fk) {
            if (! Schema::hasTable($fk['table']) || ! Schema::hasColumn($fk['table'], $fk['column'])) {
                continue;
            }

            Schema::table($fk['table'], function (Blueprint $table) use ($fk) {
                if (Schema::hasIndex($fk['table'], $fk['name'], 'foreign') || $this->foreignKeyExists($fk['table'], $fk['name'])) {
                    $table->dropForeign($fk['name']);
                }

                $table->foreign($fk['column'], $fk['name'])
                    ->references($fk['references'])
                    ->on($fk['on'])
                    ->restrictOnDelete();
            });
        }

        // 3. Add missing tenant_id -> tenants(id) FKs across all tenant-owned tables (DB-C01, DB-C03)
        foreach ($this->tenantOwnedTables as $tbl => $onDelete) {
            if (! Schema::hasTable($tbl) || ! Schema::hasColumn($tbl, 'tenant_id')) {
                continue;
            }

            $fkName = "{$tbl}_tenant_id_foreign";
            Schema::table($tbl, function (Blueprint $table) use ($tbl, $fkName, $onDelete) {
                $this->ensureForeign($table, $tbl, 'tenant_id', 'id', 'tenants', $onDelete, $fkName);
            });
        }

        // 4. Add missing tenant-scoped unique constraints (DB-C02)
        if (Schema::hasTable('credit_debit_notes')) {
            Schema::table('credit_debit_notes', function (Blueprint $table) {
                if (! Schema::hasIndex('credit_debit_notes', 'credit_debit_notes_tenant_id_note_number_unique')) {
                    if (Schema::hasIndex('credit_debit_notes', 'credit_debit_notes_tenant_id_note_number_index')) {
                        $table->dropIndex('credit_debit_notes_tenant_id_note_number_index');
                    }
                    $table->unique(['tenant_id', 'note_number'], 'credit_debit_notes_tenant_id_note_number_unique');
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (! Schema::hasIndex('purchase_orders', 'purchase_orders_tenant_id_po_number_unique')) {
                    if (Schema::hasIndex('purchase_orders', 'purchase_orders_tenant_id_po_number_index')) {
                        $table->dropIndex('purchase_orders_tenant_id_po_number_index');
                    }
                    $table->unique(['tenant_id', 'po_number'], 'purchase_orders_tenant_id_po_number_unique');
                }
            });
        }

        if (Schema::hasTable('vendors')) {
            Schema::table('vendors', function (Blueprint $table) {
                if (! Schema::hasIndex('vendors', 'vendors_tenant_id_vendor_code_unique')) {
                    if (Schema::hasIndex('vendors', 'vendors_tenant_id_vendor_code_index')) {
                        $table->dropIndex('vendors_tenant_id_vendor_code_index');
                    }
                    $table->unique(['tenant_id', 'vendor_code'], 'vendors_tenant_id_vendor_code_unique');
                }
            });
        }

        // 5. Add composite tenant query indexes (DB-M03)
        foreach ($this->compositeIndexes as $idx) {
            if (! Schema::hasTable($idx['table'])) {
                continue;
            }
            Schema::table($idx['table'], function (Blueprint $table) use ($idx) {
                if (! Schema::hasIndex($idx['table'], $idx['name'])) {
                    $table->index($idx['columns'], $idx['name']);
                }
            });
        }
    }

    public function down(): void
    {
        // 5. Drop composite indexes
        foreach (array_reverse($this->compositeIndexes) as $idx) {
            if (Schema::hasTable($idx['table']) && Schema::hasIndex($idx['table'], $idx['name'])) {
                Schema::table($idx['table'], function (Blueprint $table) use ($idx) {
                    $table->dropIndex($idx['name']);
                });
            }
        }

        // 4. Revert added tenant-scoped unique constraints to non-unique composite indexes
        if (Schema::hasTable('vendors')) {
            Schema::table('vendors', function (Blueprint $table) {
                if (Schema::hasIndex('vendors', 'vendors_tenant_id_vendor_code_unique')) {
                    $table->dropUnique('vendors_tenant_id_vendor_code_unique');
                }
                if (! Schema::hasIndex('vendors', 'vendors_tenant_id_vendor_code_index')) {
                    $table->index(['tenant_id', 'vendor_code'], 'vendors_tenant_id_vendor_code_index');
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (Schema::hasIndex('purchase_orders', 'purchase_orders_tenant_id_po_number_unique')) {
                    $table->dropUnique('purchase_orders_tenant_id_po_number_unique');
                }
                if (! Schema::hasIndex('purchase_orders', 'purchase_orders_tenant_id_po_number_index')) {
                    $table->index(['tenant_id', 'po_number'], 'purchase_orders_tenant_id_po_number_index');
                }
            });
        }

        if (Schema::hasTable('credit_debit_notes')) {
            Schema::table('credit_debit_notes', function (Blueprint $table) {
                if (Schema::hasIndex('credit_debit_notes', 'credit_debit_notes_tenant_id_note_number_unique')) {
                    $table->dropUnique('credit_debit_notes_tenant_id_note_number_unique');
                }
                if (! Schema::hasIndex('credit_debit_notes', 'credit_debit_notes_tenant_id_note_number_index')) {
                    $table->index(['tenant_id', 'note_number'], 'credit_debit_notes_tenant_id_note_number_index');
                }
            });
        }

        // 3. Drop added tenant_id foreign keys (leaving columns and tenant_id indexes intact)
        foreach (array_reverse(array_keys($this->tenantOwnedTables)) as $tbl) {
            $fkName = "{$tbl}_tenant_id_foreign";
            if (Schema::hasTable($tbl) && $this->foreignKeyExists($tbl, $fkName)) {
                Schema::table($tbl, function (Blueprint $table) use ($fkName) {
                    $table->dropForeign($fkName);
                });
            }
        }

        // 2. Restore prior CASCADE foreign keys
        foreach (array_reverse($this->cascadeToRestrictFks) as $fk) {
            if (Schema::hasTable($fk['table']) && $this->foreignKeyExists($fk['table'], $fk['name'])) {
                Schema::table($fk['table'], function (Blueprint $table) use ($fk) {
                    $table->dropForeign($fk['name']);
                    $table->foreign($fk['column'], $fk['name'])
                        ->references($fk['references'])
                        ->on($fk['on'])
                        ->cascadeOnDelete();
                });
            }
        }

        // 1. Drop business-relationship foreign keys added by this migration
        $addedFks = [
            ['purchase_order_items', 'purchase_order_items_purchase_order_id_foreign'],
            ['purchase_orders', 'purchase_orders_vendor_id_foreign'],
            ['credit_debit_note_items', 'credit_debit_note_items_product_id_foreign'],
            ['credit_debit_note_items', 'credit_debit_note_items_invoice_item_id_foreign'],
            ['credit_debit_notes', 'credit_debit_notes_created_by_user_id_foreign'],
            ['credit_debit_notes', 'credit_debit_notes_invoice_id_foreign'],
            ['credit_debit_notes', 'credit_debit_notes_customer_id_foreign'],
        ];

        foreach ($addedFks as [$tbl, $fkName]) {
            if (Schema::hasTable($tbl) && $this->foreignKeyExists($tbl, $fkName)) {
                Schema::table($tbl, function (Blueprint $table) use ($fkName) {
                    $table->dropForeign($fkName);
                });
            }
        }
    }

    private function ensureForeign(
        Blueprint $table,
        string $tableName,
        string $column,
        string $references,
        string $onTable,
        string $onDelete,
        string $fkName
    ): void {
        if (! Schema::hasColumn($tableName, $column) || ! Schema::hasTable($onTable)) {
            return;
        }
        if ($this->foreignKeyExists($tableName, $fkName)) {
            return;
        }

        $fk = $table->foreign($column, $fkName)->references($references)->on($onTable);
        match ($onDelete) {
            'cascade' => $fk->cascadeOnDelete(),
            'set null' => $fk->nullOnDelete(),
            default => $fk->restrictOnDelete(),
        };
    }

    private function foreignKeyExists(string $table, string $fkName): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            $fks = Schema::getForeignKeys($table);
            foreach ($fks as $fk) {
                if (($fk['name'] ?? null) === $fkName) {
                    return true;
                }
            }

            return false;
        }

        $db = DB::connection()->getDatabaseName();
        $row = DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
            [$db, $table, $fkName, 'FOREIGN KEY']
        );

        return $row !== null;
    }

    private function assertNoOrphansBeforeFk(): void
    {
        $pairs = [
            ['credit_debit_notes', 'customer_id', 'customers'],
            ['credit_debit_notes', 'invoice_id', 'invoices'],
            ['credit_debit_notes', 'created_by_user_id', 'users'],
            ['credit_debit_note_items', 'invoice_item_id', 'invoice_items'],
            ['credit_debit_note_items', 'product_id', 'products'],
            ['purchase_orders', 'vendor_id', 'vendors'],
            ['purchase_order_items', 'purchase_order_id', 'purchase_orders'],
        ];

        foreach (array_keys($this->tenantOwnedTables) as $tbl) {
            $pairs[] = [$tbl, 'tenant_id', 'tenants'];
        }

        foreach ($pairs as [$child, $fk, $parent]) {
            if (! Schema::hasTable($child) || ! Schema::hasColumn($child, $fk) || ! Schema::hasTable($parent)) {
                continue;
            }

            $orphanCount = DB::table($child)
                ->whereNotNull($fk)
                ->whereNotExists(function ($q) use ($child, $fk, $parent) {
                    $q->selectRaw('1')
                        ->from($parent)
                        ->whereColumn("{$parent}.id", "{$child}.{$fk}");
                })
                ->count();

            if ($orphanCount > 0) {
                throw new RuntimeException(
                    "Migration aborted: [{$child}.{$fk}] has {$orphanCount} orphan record(s) not present in [{$parent}.id]. Reconcile orphan rows before applying FK constraint."
                );
            }
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function assertNoDuplicatesBeforeUnique(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $col) {
            if (! Schema::hasColumn($table, $col)) {
                return;
            }
        }

        $q = DB::table($table)->select($columns);
        foreach ($columns as $col) {
            $q->whereNotNull($col);
        }

        $dup = $q->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($dup !== null) {
            throw new RuntimeException(
                "Migration aborted: duplicate values exist in [{$table}] on (".implode(', ', $columns).'). Deduplicate records before creating unique index.'
            );
        }
    }
};
