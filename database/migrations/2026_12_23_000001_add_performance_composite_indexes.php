<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['tenant_id', 'invoice_date'], 'idx_inv_tenant_date');
            $table->index(['tenant_id', 'status', 'due_date'], 'idx_inv_tenant_status_due');
            $table->index(['tenant_id', 'salesperson_id', 'invoice_date'], 'idx_inv_tenant_sp_date');
        });

        Schema::table('credit_debit_notes', function (Blueprint $table) {
            $table->index(['tenant_id', 'invoice_id', 'status'], 'idx_cdn_tenant_inv_status');
        });

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->index(['tenant_id', 'payment_mode', 'receipt_date'], 'idx_rcp_tenant_mode_date');
            $table->index(['tenant_id', 'sales_order_id', 'payment_mode'], 'idx_rcp_tenant_so_mode');
        });

        Schema::table('commercial_shipments', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'shipment_date'], 'idx_shp_tenant_status_date');
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'order_date'], 'idx_so_tenant_status_date');
        });

        Schema::table('followup_tasks', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'due_date'], 'idx_ft_tenant_status_due');
        });

        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->index(['tenant_id', 'status'], 'idx_soi_tenant_status');
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->dropIndex('idx_soi_tenant_status');
        });

        Schema::table('followup_tasks', function (Blueprint $table) {
            $table->dropIndex('idx_ft_tenant_status_due');
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropIndex('idx_so_tenant_status_date');
        });

        Schema::table('commercial_shipments', function (Blueprint $table) {
            $table->dropIndex('idx_shp_tenant_status_date');
        });

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->dropIndex('idx_rcp_tenant_so_mode');
            $table->dropIndex('idx_rcp_tenant_mode_date');
        });

        Schema::table('credit_debit_notes', function (Blueprint $table) {
            $table->dropIndex('idx_cdn_tenant_inv_status');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('idx_inv_tenant_sp_date');
            $table->dropIndex('idx_inv_tenant_status_due');
            $table->dropIndex('idx_inv_tenant_date');
        });
    }
};
