<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class PurchaseOrdersExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return PurchaseOrder::with('vendor')->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'PO No.',
            'PO Date',
            'Vendor',
            'Expected Delivery',
            'Subtotal',
            'Tax Amount',
            'Total Amount',
            'Payment Terms',
            'Status',
        ];
    }

    public function map(mixed $purchaseOrder): array
    {
        return [
            sanitizeExcelCell($purchaseOrder->po_number),
            $purchaseOrder->po_date ? $purchaseOrder->po_date->format('Y-m-d') : '',
            sanitizeExcelCell($purchaseOrder->vendor?->company_name ?? ''),
            $purchaseOrder->expected_delivery_date ? $purchaseOrder->expected_delivery_date->format('Y-m-d') : '',
            (float) $purchaseOrder->subtotal,
            (float) $purchaseOrder->tax_amount,
            (float) $purchaseOrder->total_amount,
            sanitizeExcelCell($purchaseOrder->payment_terms ?? ''),
            sanitizeExcelCell($purchaseOrder->status ?? ''),
        ];
    }

    public function title(): string
    {
        return 'Purchase Orders';
    }
}
