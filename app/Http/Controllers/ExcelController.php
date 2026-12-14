<?php

namespace App\Http\Controllers;

use App\Exports\MasterWorkbookExport;
use App\Models\CommercialShipment;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class ExcelController extends Controller
{
    public function index()
    {
        $this->authorizePermissionAction('export-excel', 'Unauthorized: You do not have permission to access Excel exports.');

        $stats = [
            'customers_count' => Customer::count(),
            'products_count' => Product::count(),
            'quotations_count' => Quotation::count(),
            'orders_count' => SalesOrder::count(),
            'order_items_count' => SalesOrderItem::count(),
            'shipments_count' => CommercialShipment::count(),
            'invoices_count' => Invoice::count(),
            'credit_debit_notes_count' => CreditDebitNote::count(),
            'purchase_orders_count' => PurchaseOrder::count(),
            'receipts_count' => PaymentReceipt::count(),
        ];

        return view('excel.index', compact('stats'));
    }

    public function export()
    {
        $this->authorizePermissionAction('export-excel', 'Unauthorized: You do not have permission to export organization workbooks.');

        try {
            return Excel::download(
                new MasterWorkbookExport,
                'ERP_Master_Export_'.date('Y-m-d').'.xlsx'
            );
        } catch (\Throwable $e) {
            Log::error('Master Excel export failed: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to generate Excel export'));
        }
    }
}
