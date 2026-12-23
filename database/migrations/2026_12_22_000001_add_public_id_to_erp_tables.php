<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables receiving cryptographic 32-char opaque public_id identifiers.
     *
     * @var array<int, string>
     */
    private array $tables = [
        'customers',
        'vendors',
        'products',
        'product_categories',
        'product_documents',
        'quotations',
        'sales_orders',
        'invoices',
        'purchase_orders',
        'commercial_shipments',
        'transporters',
        'credit_debit_notes',
        'payment_receipts',
        'business_documents',
        'leads',
        'samples',
        'production_batches',
        'followup_tasks',
        'bank_accounts',
        'users',
        'tenants',
        'notifications',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            if (! Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('public_id', 32)->nullable()->after('id');
                });
            }

            DB::table($tableName)
                ->whereNull('public_id')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($tableName): void {
                    foreach ($rows as $row) {
                        DB::table($tableName)
                            ->where('id', $row->id)
                            ->update(['public_id' => bin2hex(random_bytes(16))]);
                    }
                });

            $uniqueIndexName = "{$tableName}_public_id_unique";
            $hasUnique = collect(Schema::getIndexes($tableName))
                ->contains(fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === ['public_id']);

            if (! $hasUnique) {
                Schema::table($tableName, function (Blueprint $table) use ($uniqueIndexName): void {
                    $table->unique('public_id', $uniqueIndexName);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->tables) as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'public_id')) {
                continue;
            }

            $indexes = collect(Schema::getIndexes($tableName))
                ->filter(fn (array $idx): bool => ($idx['columns'] ?? []) === ['public_id']);

            Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $idx) {
                    if ($idx['unique'] ?? false) {
                        $table->dropUnique($idx['name']);
                    } else {
                        $table->dropIndex($idx['name']);
                    }
                }
                $table->dropColumn('public_id');
            });
        }
    }
};
