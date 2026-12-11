<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (! Schema::hasColumn('invoices', 'other_charges')) {
                    $table->decimal('other_charges', 12, 2)->default(0)->after('freight_amount');
                }
                if (! Schema::hasColumn('invoices', 'gst_rate')) {
                    $table->decimal('gst_rate', 5, 2)->default(5.00)->after('subtotal');
                }
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'tax_rate')) {
                    $table->decimal('tax_rate', 5, 2)->default(5.00)->after('hsn_code');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('invoices', 'other_charges')) {
                    $cols[] = 'other_charges';
                }
                if (Schema::hasColumn('invoices', 'gst_rate')) {
                    $cols[] = 'gst_rate';
                }
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'tax_rate')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('tax_rate');
            });
        }
    }
};
