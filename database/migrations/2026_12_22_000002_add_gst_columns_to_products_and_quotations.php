<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'tax_rate_percent')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->decimal('tax_rate_percent', 5, 2)->default(5.00)->after('standard_cost');
            });
        }

        if (Schema::hasTable('quotations') && ! Schema::hasColumn('quotations', 'gst_rate')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->decimal('gst_rate', 5, 2)->default(5.00)->after('tax_rate');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('quotations') && Schema::hasColumn('quotations', 'gst_rate')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->dropColumn('gst_rate');
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'tax_rate_percent')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropColumn('tax_rate_percent');
            });
        }
    }
};
