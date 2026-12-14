<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class MasterWorkbookExport implements Export, WithMultipleSheets
{
    public function sheets(): array
    {
        return [
            new CustomersExport,
            new ProductsExport,
            new QuotationsExport,
            new SalesOrdersExport,
            new ShipmentsExport,
            new InvoicesExport,
            new CreditDebitNotesExport,
            new PurchaseOrdersExport,
        ];
    }
}
