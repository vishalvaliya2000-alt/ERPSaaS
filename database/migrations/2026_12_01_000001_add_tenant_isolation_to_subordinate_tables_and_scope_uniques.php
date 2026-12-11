<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $subordinateTables = [
            'contacts',
            'courier_shipments',
            'ai_insights',
            'document_versions',
            'notifications',
        ];

        foreach ($subordinateTables as $tbl) {
            if (Schema::hasTable($tbl) && ! Schema::hasColumn($tbl, 'tenant_id')) {
                Schema::table($tbl, function (Blueprint $table) {
                    $table->unsignedBigInteger('tenant_id')->nullable()->after('id')->index();
                });
            }
        }

        // Portable SQL backfills (works on both MySQL and SQLite)
        if (Schema::hasTable('contacts') && Schema::hasTable('customers') && Schema::hasColumn('contacts', 'tenant_id')) {
            DB::statement('
                UPDATE contacts
                SET tenant_id = (
                    SELECT customers.tenant_id
                    FROM customers
                    WHERE customers.id = contacts.customer_id
                )
                WHERE tenant_id IS NULL
                  AND customer_id IS NOT NULL
                  AND EXISTS (
                    SELECT 1 FROM customers WHERE customers.id = contacts.customer_id
                  )
            ');
        }

        if (Schema::hasTable('ai_insights') && Schema::hasTable('customers') && Schema::hasColumn('ai_insights', 'tenant_id')) {
            DB::statement('
                UPDATE ai_insights
                SET tenant_id = (
                    SELECT customers.tenant_id
                    FROM customers
                    WHERE customers.id = ai_insights.customer_id
                )
                WHERE tenant_id IS NULL
                  AND customer_id IS NOT NULL
                  AND EXISTS (
                    SELECT 1 FROM customers WHERE customers.id = ai_insights.customer_id
                  )
            ');
        }

        if (Schema::hasTable('courier_shipments') && Schema::hasTable('samples') && Schema::hasColumn('courier_shipments', 'tenant_id')) {
            DB::statement('
                UPDATE courier_shipments
                SET tenant_id = (
                    SELECT samples.tenant_id
                    FROM samples
                    WHERE samples.id = courier_shipments.sample_id
                )
                WHERE tenant_id IS NULL
                  AND sample_id IS NOT NULL
                  AND EXISTS (
                    SELECT 1 FROM samples WHERE samples.id = courier_shipments.sample_id
                  )
            ');
        }

        if (Schema::hasTable('document_versions') && Schema::hasTable('business_documents') && Schema::hasColumn('document_versions', 'tenant_id')) {
            DB::statement('
                UPDATE document_versions
                SET tenant_id = (
                    SELECT business_documents.tenant_id
                    FROM business_documents
                    WHERE business_documents.id = document_versions.document_id
                )
                WHERE tenant_id IS NULL
                  AND document_id IS NOT NULL
                  AND EXISTS (
                    SELECT 1 FROM business_documents WHERE business_documents.id = document_versions.document_id
                  )
            ');
        }

        // Scope commercial_shipments.lr_number unique index to (tenant_id, lr_number)
        if (Schema::hasTable('commercial_shipments')) {
            Schema::table('commercial_shipments', function (Blueprint $table) {
                if (Schema::hasIndex('commercial_shipments', 'commercial_shipments_lr_number_unique')) {
                    $table->dropUnique('commercial_shipments_lr_number_unique');
                } elseif (Schema::hasIndex('commercial_shipments', ['lr_number'], 'unique')) {
                    $table->dropUnique(['lr_number']);
                }

                if (! Schema::hasIndex('commercial_shipments', 'commercial_shipments_tenant_id_lr_number_unique')) {
                    $table->unique(['tenant_id', 'lr_number'], 'commercial_shipments_tenant_id_lr_number_unique');
                }
            });
        }

        // Scope samples.awb_number unique index to (tenant_id, awb_number)
        if (Schema::hasTable('samples')) {
            Schema::table('samples', function (Blueprint $table) {
                if (Schema::hasIndex('samples', 'samples_awb_number_unique')) {
                    $table->dropUnique('samples_awb_number_unique');
                } elseif (Schema::hasIndex('samples', ['awb_number'], 'unique')) {
                    $table->dropUnique(['awb_number']);
                }

                if (! Schema::hasIndex('samples', 'samples_tenant_id_awb_number_unique')) {
                    $table->unique(['tenant_id', 'awb_number'], 'samples_tenant_id_awb_number_unique');
                }
            });
        }
    }

    public function down(): void
    {
        /*
         * Rollback safety limitation:
         * Once tenant-scoped composite unique constraints are active, different tenants
         * may legitimately store identical non-null `awb_number` or `lr_number` values.
         * Because MySQL DDL is non-transactional, dropping either composite unique index
         * before checking for cross-tenant duplicates would leave that table unindexed
         * if restoring the global unique constraint fails with SQLSTATE 23000 (1062).
         * Verify both tables have zero cross-tenant duplicates BEFORE running any DDL.
         */
        $this->assertNoCrossTenantDuplicates('samples', 'awb_number');
        $this->assertNoCrossTenantDuplicates('commercial_shipments', 'lr_number');

        if (Schema::hasTable('samples')) {
            Schema::table('samples', function (Blueprint $table) {
                if (Schema::hasIndex('samples', 'samples_tenant_id_awb_number_unique')) {
                    $table->dropUnique('samples_tenant_id_awb_number_unique');
                }
                if (! Schema::hasIndex('samples', 'samples_awb_number_unique')) {
                    $table->unique('awb_number', 'samples_awb_number_unique');
                }
            });
        }

        if (Schema::hasTable('commercial_shipments')) {
            Schema::table('commercial_shipments', function (Blueprint $table) {
                if (Schema::hasIndex('commercial_shipments', 'commercial_shipments_tenant_id_lr_number_unique')) {
                    $table->dropUnique('commercial_shipments_tenant_id_lr_number_unique');
                }
                if (! Schema::hasIndex('commercial_shipments', 'commercial_shipments_lr_number_unique')) {
                    $table->unique('lr_number', 'commercial_shipments_lr_number_unique');
                }
            });
        }

        $subordinateTables = [
            'notifications',
            'document_versions',
            'ai_insights',
            'courier_shipments',
            'contacts',
        ];

        foreach ($subordinateTables as $tbl) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'tenant_id')) {
                Schema::table($tbl, function (Blueprint $table) use ($tbl) {
                    if (Schema::hasIndex($tbl, $tbl.'_tenant_id_index')) {
                        $table->dropIndex($tbl.'_tenant_id_index');
                    } elseif (Schema::hasIndex($tbl, ['tenant_id'])) {
                        $table->dropIndex(['tenant_id']);
                    }
                    $table->dropColumn('tenant_id');
                });
            }
        }
    }

    private function assertNoCrossTenantDuplicates(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $duplicate = DB::table($table)
            ->select($column)
            ->whereNotNull($column)
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new RuntimeException(
                "Cannot roll back tenant-scoped unique constraint on [{$table}.{$column}]: "
                ."cross-tenant duplicate value [{$duplicate->{$column}}] exists. "
                .'Resolve duplicates before reverting to a global unique index.'
            );
        }
    }
};
