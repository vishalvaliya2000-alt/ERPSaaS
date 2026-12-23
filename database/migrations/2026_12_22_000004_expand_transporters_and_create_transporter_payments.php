<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Expand transporters directory
        if (Schema::hasTable('transporters')) {
            Schema::table('transporters', function (Blueprint $table): void {
                if (! Schema::hasColumn('transporters', 'transporter_code')) {
                    $table->string('transporter_code', 50)->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('transporters', 'email')) {
                    $table->string('email', 150)->nullable()->after('phone');
                }
                if (! Schema::hasColumn('transporters', 'pan_number')) {
                    $table->string('pan_number', 30)->nullable()->after('transporter_id_gst');
                }
                if (! Schema::hasColumn('transporters', 'registration_number')) {
                    $table->string('registration_number', 80)->nullable()->after('pan_number');
                }
                if (! Schema::hasColumn('transporters', 'operating_areas')) {
                    $table->text('operating_areas')->nullable()->after('branch_address');
                }
                if (! Schema::hasColumn('transporters', 'vehicle_types')) {
                    $table->string('vehicle_types', 255)->nullable()->after('operating_areas');
                }
                if (! Schema::hasColumn('transporters', 'bank_name')) {
                    $table->string('bank_name', 120)->nullable()->after('vehicle_types');
                }
                if (! Schema::hasColumn('transporters', 'account_number')) {
                    $table->string('account_number', 50)->nullable()->after('bank_name');
                }
                if (! Schema::hasColumn('transporters', 'ifsc_code')) {
                    $table->string('ifsc_code', 30)->nullable()->after('account_number');
                }
                if (! Schema::hasColumn('transporters', 'opening_balance')) {
                    $table->decimal('opening_balance', 12, 2)->default(0.00)->after('ifsc_code');
                }
            });

            $hasCodeUnique = collect(Schema::getIndexes('transporters'))
                ->contains(fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === ['tenant_id', 'transporter_code']);

            if (! $hasCodeUnique) {
                Schema::table('transporters', function (Blueprint $table): void {
                    $table->unique(['tenant_id', 'transporter_code'], 'transporters_tenant_code_unique');
                });
            }
        }

        // 2. Link commercial_shipments to transporters
        if (Schema::hasTable('commercial_shipments') && ! Schema::hasColumn('commercial_shipments', 'transporter_id')) {
            Schema::table('commercial_shipments', function (Blueprint $table): void {
                $table->foreignId('transporter_id')
                    ->nullable()
                    ->after('transporter')
                    ->constrained('transporters')
                    ->nullOnDelete();

                $table->index(['tenant_id', 'transporter_id'], 'commercial_shipments_tenant_transporter_idx');
            });
        }

        // 3. Create transporter_payments table
        if (! Schema::hasTable('transporter_payments')) {
            Schema::create('transporter_payments', function (Blueprint $table): void {
                $table->id();
                $table->string('public_id', 32)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('transporter_id')->constrained('transporters')->cascadeOnDelete();
                $table->foreignId('commercial_shipment_id')->nullable()->constrained('commercial_shipments')->nullOnDelete();
                $table->string('entry_type', 30)->default('PAYMENT');
                $table->date('payment_date');
                $table->decimal('amount', 12, 2);
                $table->string('payment_mode', 40)->nullable();
                $table->string('reference_number', 100)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['tenant_id', 'transporter_id', 'payment_date'], 'transporter_payments_tenant_transp_date_idx');
            });
        }

        // 4. Scope commercial_shipments.lr_number & samples.awb_number unique constraints to tenant_id
        $this->scopeUniqueColumnToTenant('commercial_shipments', 'lr_number', 'commercial_shipments_tenant_lr_unique');
        $this->scopeUniqueColumnToTenant('samples', 'awb_number', 'samples_tenant_awb_unique');
    }

    public function down(): void
    {
        $this->unscopeUniqueColumnFromTenant('samples', 'awb_number', 'samples_tenant_awb_unique', 'samples_awb_number_unique');
        $this->unscopeUniqueColumnFromTenant('commercial_shipments', 'lr_number', 'commercial_shipments_tenant_lr_unique', 'commercial_shipments_lr_number_unique');

        Schema::dropIfExists('transporter_payments');

        if (Schema::hasTable('commercial_shipments') && Schema::hasColumn('commercial_shipments', 'transporter_id')) {
            Schema::table('commercial_shipments', function (Blueprint $table): void {
                $table->dropForeign(['transporter_id']);
                $table->dropIndex('commercial_shipments_tenant_transporter_idx');
                $table->dropColumn('transporter_id');
            });
        }

        if (Schema::hasTable('transporters')) {
            $indexes = collect(Schema::getIndexes('transporters'));
            Schema::table('transporters', function (Blueprint $table) use ($indexes): void {
                if ($indexes->contains(fn (array $idx): bool => $idx['name'] === 'transporters_tenant_code_unique')) {
                    $table->dropUnique('transporters_tenant_code_unique');
                }
                $cols = [
                    'transporter_code',
                    'email',
                    'pan_number',
                    'registration_number',
                    'operating_areas',
                    'vehicle_types',
                    'bank_name',
                    'account_number',
                    'ifsc_code',
                    'opening_balance',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('transporters', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }

    private function scopeUniqueColumnToTenant(string $tableName, string $column, string $newIndexName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $column) || ! Schema::hasColumn($tableName, 'tenant_id')) {
            return;
        }

        $indexes = collect(Schema::getIndexes($tableName));

        $globalUnique = $indexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === [$column]
        );

        $tenantUnique = $indexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === ['tenant_id', $column]
        );

        Schema::table($tableName, function (Blueprint $table) use ($globalUnique, $tenantUnique, $column, $newIndexName): void {
            if ($globalUnique) {
                $table->dropUnique($globalUnique['name']);
            }
            if (! $tenantUnique) {
                $table->unique(['tenant_id', $column], $newIndexName);
            }
        });
    }

    private function unscopeUniqueColumnFromTenant(string $tableName, string $column, string $tenantIndexName, string $globalIndexName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $column)) {
            return;
        }

        $indexes = collect(Schema::getIndexes($tableName));
        $tenantUnique = $indexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === ['tenant_id', $column]
        );
        $globalUnique = $indexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true && ($idx['columns'] ?? []) === [$column]
        );

        Schema::table($tableName, function (Blueprint $table) use ($tenantUnique, $globalUnique, $column, $globalIndexName): void {
            if ($tenantUnique) {
                $table->dropUnique($tenantUnique['name']);
            }
            if (! $globalUnique) {
                $table->unique($column, $globalIndexName);
            }
        });
    }
};
