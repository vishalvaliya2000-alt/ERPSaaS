<?php

namespace App\Http\Controllers;

use App\Exports\CustomersExport;
use App\Exports\InvoicesExport;
use App\Exports\MasterWorkbookExport;
use App\Exports\ProductsExport;
use App\Exports\SalesOrdersExport;
use App\Models\CommercialShipment;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class ExcelController extends Controller
{
    public function index()
    {
        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $stats = [
            'customers_count' => Customer::where('tenant_id', $tenantId)->count(),
            'products_count' => Product::where('tenant_id', $tenantId)->count(),
            'orders_count' => SalesOrder::where('tenant_id', $tenantId)->count(),
            'order_items_count' => SalesOrderItem::where('tenant_id', $tenantId)->count(),
            'shipments_count' => CommercialShipment::where('tenant_id', $tenantId)->count(),
            'invoices_count' => Invoice::where('tenant_id', $tenantId)->count(),
            'receipts_count' => PaymentReceipt::where('tenant_id', $tenantId)->count(),
        ];

        return view('excel.index', compact('stats'));
    }

    public function export(Request $request)
    {
        $this->authorizeExport();

        $type = strtolower((string) $request->query('type', 'master'));
        $dateSuffix = date('Y-m-d');

        try {
            return match ($type) {
                'customers' => Excel::download(new CustomersExport, "ERP_Customers_{$dateSuffix}.xlsx"),
                'products' => Excel::download(new ProductsExport, "ERP_Products_{$dateSuffix}.xlsx"),
                'orders' => Excel::download(new SalesOrdersExport, "ERP_Sales_Orders_{$dateSuffix}.xlsx"),
                'invoices' => Excel::download(new InvoicesExport, "ERP_Invoices_{$dateSuffix}.xlsx"),
                default => Excel::download(new MasterWorkbookExport, "ERP_Master_Export_{$dateSuffix}.xlsx"),
            };
        } catch (\Throwable $e) {
            Log::error('Excel export failed: '.$e->getMessage(), [
                'exception' => $e,
                'type' => $type,
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to generate Excel export: '.$e->getMessage()
                : 'Failed to generate Excel export. Please try again.';

            return back()->with('error', $errMsg);
        }
    }

    protected function authorizeExport(): void
    {
        $user = auth()->user();
        $tenantId = TenantManager::getTenantId();

        if (! $user || ! $tenantId || (int) $user->tenant_id !== (int) $tenantId) {
            abort(403, 'Unauthorized.');
        }

        if ($user->isAdmin() || $user->can('export-excel')) {
            return;
        }

        $effectiveRole = $user->role;
        if ($effectiveRole === null && $user->roles->isEmpty() && $user->exists) {
            $effectiveRole = User::whereKey($user->id)->value('role');
        }

        $allowedRoles = ['OWNER', 'ADMIN', 'MANAGING_DIRECTOR', 'SALES', 'DISPATCH', 'ACCOUNTS'];
        if (! $user->hasAnyRole($allowedRoles) && ! in_array(strtoupper((string) ($effectiveRole ?? '')), $allowedRoles, true)) {
            abort(403, 'Unauthorized: Your role does not have permission to export ERP workbooks.');
        }
    }
}
