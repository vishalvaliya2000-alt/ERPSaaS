<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Salesperson attribution on customers, quotations, sales_orders, invoices
        foreach (['customers', 'quotations', 'sales_orders', 'invoices'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'salesperson_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                    $table->foreignId('salesperson_id')
                        ->nullable()
                        ->after('tenant_id')
                        ->constrained('users')
                        ->nullOnDelete();

                    $table->index(['tenant_id', 'salesperson_id'], "{$tableName}_tenant_salesperson_idx");
                });
            }
        }

        // 2. Client logo path on customers
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'logo_path')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->string('logo_path', 255)->nullable()->after('website');
            });
        }

        // 3. Readable title on business_documents (supports 'CLIENT_DOC' within existing string(30) document_type)
        if (Schema::hasTable('business_documents') && ! Schema::hasColumn('business_documents', 'title')) {
            Schema::table('business_documents', function (Blueprint $table): void {
                $table->string('title', 255)->nullable()->after('document_number');
            });
        }

        // 4. Add nullable tenant_id to child tables missing BelongsToTenant & backfill from parent
        $tenantChildTables = [
            'contacts' => ['parent' => 'customers', 'fk' => 'customer_id'],
            'ai_insights' => ['parent' => 'customers', 'fk' => 'customer_id'],
            'courier_shipments' => ['parent' => 'samples', 'fk' => 'sample_id'],
            'document_versions' => ['parent' => 'business_documents', 'fk' => 'document_id'],
        ];

        foreach ($tenantChildTables as $tableName => $meta) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'tenant_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->foreignId('tenant_id')
                        ->nullable()
                        ->after('id')
                        ->constrained('tenants')
                        ->nullOnDelete();
                });
            }

            $parent = $meta['parent'];
            $fk = $meta['fk'];
            if (Schema::hasTable($parent)) {
                DB::table($tableName)
                    ->whereNull('tenant_id')
                    ->orderBy('id')
                    ->chunkById(500, function ($rows) use ($tableName, $parent, $fk): void {
                        $fkIds = collect($rows)->pluck($fk)->filter()->unique()->values()->all();
                        if (empty($fkIds)) {
                            return;
                        }
                        $parentTenants = DB::table($parent)
                            ->whereIn('id', $fkIds)
                            ->pluck('tenant_id', 'id');

                        foreach ($rows as $row) {
                            $tenantId = $parentTenants[$row->{$fk}] ?? null;
                            if ($tenantId !== null) {
                                DB::table($tableName)
                                    ->where('id', $row->id)
                                    ->update(['tenant_id' => $tenantId]);
                            }
                        }
                    });
            }
        }

        // 5. Harden notifications table
        if (Schema::hasTable('notifications')) {
            Schema::table('notifications', function (Blueprint $table): void {
                if (! Schema::hasColumn('notifications', 'tenant_id')) {
                    $table->foreignId('tenant_id')
                        ->nullable()
                        ->after('id')
                        ->constrained('tenants')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('notifications', 'user_id')) {
                    $table->foreignId('user_id')
                        ->nullable()
                        ->after('tenant_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('notifications', 'dedup_key')) {
                    $table->string('dedup_key', 191)->nullable()->after('entity_id');
                }
                if (! Schema::hasColumn('notifications', 'action_url')) {
                    $table->string('action_url', 255)->nullable()->after('dedup_key');
                }
                if (! Schema::hasColumn('notifications', 'metadata')) {
                    $table->json('metadata')->nullable()->after('action_url');
                }
            });

            $notifIndexes = collect(Schema::getIndexes('notifications'));
            $hasDedupUnique = $notifIndexes->contains(
                fn (array $idx): bool => ($idx['unique'] ?? false) === true
                    && ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'dedup_key']
            );
            $hasUnreadIdx = $notifIndexes->contains(
                fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'read']
            );

            Schema::table('notifications', function (Blueprint $table) use ($hasDedupUnique, $hasUnreadIdx): void {
                if (! $hasDedupUnique) {
                    $table->unique(['tenant_id', 'user_id', 'dedup_key'], 'notifications_tenant_user_dedup_unique');
                }
                if (! $hasUnreadIdx) {
                    $table->index(['tenant_id', 'user_id', 'read'], 'notifications_tenant_user_read_idx');
                }
            });
        }

        // 6. Create reorder_opportunities table
        if (! Schema::hasTable('reorder_opportunities')) {
            Schema::create('reorder_opportunities', function (Blueprint $table): void {
                $table->id();
                $table->string('public_id', 32)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->decimal('ordered_qty', 12, 2)->default(0);
                $table->decimal('supplied_qty', 12, 2)->default(0);
                $table->decimal('remaining_qty', 12, 2)->default(0);
                $table->decimal('fulfillment_pct', 5, 2)->default(0);
                $table->decimal('threshold_pct', 5, 2)->default(90.00);
                $table->decimal('unit_price', 12, 2)->default(0);
                $table->string('currency', 10)->default('INR');
                $table->string('unit', 20)->default('KG');
                $table->string('status', 30)->default('OPEN');
                $table->string('dedup_key', 191);
                $table->timestamp('last_notified_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'dedup_key'], 'reorder_opps_tenant_dedup_unique');
                $table->index(['tenant_id', 'customer_id', 'status'], 'reorder_opps_tenant_cust_status_idx');
                $table->index(['tenant_id', 'assigned_user_id', 'status'], 'reorder_opps_tenant_user_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reorder_opportunities');

        if (Schema::hasTable('notifications')) {
            $notifIndexes = collect(Schema::getIndexes('notifications'));
            Schema::table('notifications', function (Blueprint $table) use ($notifIndexes): void {
                if (Schema::hasColumn('notifications', 'user_id')) {
                    $table->dropConstrainedForeignId('user_id');
                }
                if (Schema::hasColumn('notifications', 'tenant_id')) {
                    $table->dropConstrainedForeignId('tenant_id');
                }
                if ($notifIndexes->contains(fn (array $idx): bool => $idx['name'] === 'notifications_tenant_user_dedup_unique')) {
                    $table->dropUnique('notifications_tenant_user_dedup_unique');
                }
                if ($notifIndexes->contains(fn (array $idx): bool => $idx['name'] === 'notifications_tenant_user_read_idx')) {
                    $table->dropIndex('notifications_tenant_user_read_idx');
                }
                foreach (['dedup_key', 'action_url', 'metadata'] as $col) {
                    if (Schema::hasColumn('notifications', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        foreach (['document_versions', 'courier_shipments', 'ai_insights', 'contacts'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'tenant_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropConstrainedForeignId('tenant_id');
                });
            }
        }

        if (Schema::hasTable('business_documents') && Schema::hasColumn('business_documents', 'title')) {
            Schema::table('business_documents', function (Blueprint $table): void {
                $table->dropColumn('title');
            });
        }

        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'logo_path')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropColumn('logo_path');
            });
        }

        foreach (['invoices', 'sales_orders', 'quotations', 'customers'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'salesperson_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                    $table->dropForeign([$tableName === 'invoices' ? 'salesperson_id' : 'salesperson_id']);
                    $table->dropIndex("{$tableName}_tenant_salesperson_idx");
                    $table->dropColumn('salesperson_id');
                });
            }
        }
    }
};
