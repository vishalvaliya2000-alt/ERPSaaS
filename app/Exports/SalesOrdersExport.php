<?php

namespace App\Exports;

use App\Models\SalesOrderItem;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class SalesOrdersExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return SalesOrderItem::with(['salesOrder.customer', 'product'])->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function map(mixed $item): array
    {
        $so = $item->salesOrder;

        return [
            sanitizeExcelCell($so?->order_number ?? ''),
            $so?->order_date ? $so->order_date->format('Y-m-d') : '',
            sanitizeExcelCell($so?->customer?->company_name ?? ''),
            sanitizeExcelCell($item->product?->product_name ?? ''),
            (float) $item->order_qty,
            (float) $item->rate,
            (float) $item->order_value,
            (float) $item->shipped_qty,
            (float) $item->balance_qty,
            sanitizeExcelCell($item->status),
        ];
    }

    public function headings(): array
    {
        return [
            'Order No.',
            'Order Date',
            'Customer',
            'Product',
            'Order Qty',
            'Rate',
            'Order Value',
            'Shipped Qty',
            'Balance Qty',
            'Status',
        ];
    }

    public function title(): string
    {
        return 'Sales Orders';
    }
}
