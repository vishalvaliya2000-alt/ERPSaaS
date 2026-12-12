<?php

namespace Database\Seeders;

use App\Models\CommercialShipment;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class TestDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Tenant
        $tenant = Tenant::firstOrCreate(['id' => 1], [
            'name' => 'Acme Industries (TEST ENV)',
            'slug' => 'test-acme',
        ]);

        // 2. Admin User
        $user = User::where('email', 'admin@example.com')->first();
        if (! $user) {
            $user = User::provision([
                'name' => 'Test Administrator',
                'email' => 'admin@example.com',
                'password' => bcrypt('password123'),
            ], [
                'tenant_id' => $tenant->id,
                'role' => 'OWNER',
                'is_active' => true,
            ]);
        }
        $tenant->users()->syncWithoutDetaching([$user->id => ['role' => 'OWNER', 'is_default' => true]]);

        // Roles
        $ownerRole = Role::firstOrCreate(['name' => 'OWNER', 'guard_name' => 'web']);
        $user->syncRoles([$ownerRole]);

        TenantManager::runAsTenant($tenant, function () use ($tenant) {
            // 3. Product Categories & Products
            $garlic = ProductCategory::firstOrCreate(['tenant_id' => $tenant->id, 'slug' => 'garlic'], ['name' => 'Garlic']);
            $product = Product::firstOrCreate(
                ['tenant_id' => $tenant->id, 'product_code' => 'DEMO-PROD-A'],
                [
                    'product_name' => 'Demo Product A',
                    'category_id' => $garlic->id,
                    'uom' => 'KG',
                    'standard_rate' => 120.0,
                    'standard_cost' => 90.0,
                    'hsn_code' => '07129090',
                    'packaging' => '25 KG Bag',
                    'is_active' => true,
                ]
            );

            // 4. Customers
            $customerA = Customer::firstOrCreate(
                ['tenant_id' => $tenant->id, 'customer_code' => 'DEMO-CUST-A'],
                [
                    'company_name' => 'Demo Customer A',
                    'gst_number' => '24DEMOA0001Z1',
                ]
            );

            $customerB = Customer::firstOrCreate(
                ['tenant_id' => $tenant->id, 'customer_code' => 'DEMO-CUST-B'],
                [
                    'company_name' => 'Demo Customer B',
                    'gst_number' => '24DEMOB0001Z1',
                ]
            );

            // 5. Orders & Shipments & Invoices
            $order = SalesOrder::firstOrCreate(
                ['tenant_id' => $tenant->id, 'order_number' => 'DEMO-ORD-1'],
                [
                    'customer_id' => $customerA->id,
                    'po_number' => 'DEMO-PO-1',
                    'total_amount' => 1200.0,
                    'status' => 'CONFIRMED',
                ]
            );

            SalesOrderItem::firstOrCreate(
                ['tenant_id' => $tenant->id, 'sales_order_id' => $order->id, 'product_id' => $product->id],
                [
                    'order_qty' => 10,
                    'rate' => 120.0,
                    'order_value' => 1200.0,
                    'shipped_qty' => 10,
                    'balance_qty' => 0,
                ]
            );

            $shipment = CommercialShipment::firstOrCreate(
                ['tenant_id' => $tenant->id, 'shipment_number' => 'DEMO-SHP-1'],
                [
                    'sales_order_id' => $order->id,
                    'shipment_date' => now(),
                    'transporter' => 'Demo Transporter',
                    'lr_number' => 'DEMO-LR-1',
                    'status' => 'DELIVERED',
                ]
            );

            Invoice::firstOrCreate(
                ['tenant_id' => $tenant->id, 'invoice_number' => 'DEMO-INV-1'],
                [
                    'customer_id' => $customerA->id,
                    'sales_order_id' => $order->id,
                    'commercial_shipment_id' => $shipment->id,
                    'invoice_date' => now(),
                    'due_date' => now()->addDays(30),
                    'total_amount' => 1200.0,
                    'balance_due' => 1200.0,
                    'status' => 'ISSUED',
                ]
            );
        });
    }
}
