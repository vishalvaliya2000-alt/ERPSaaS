<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\CommercialShipment;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class ShipmentsExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return CommercialShipment::with('salesOrder.customer')->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Shipment No.',
            'LR Number',
            'Dispatch Date',
            'Order No.',
            'Customer',
            'Transporter',
            'Vehicle No.',
            'Destination',
            'Freight Type',
            'Freight Amount',
            'Status',
        ];
    }

    public function map(mixed $shipment): array
    {
        return [
            sanitizeExcelCell($shipment->shipment_number),
            sanitizeExcelCell($shipment->lr_number ?? ''),
            $shipment->shipment_date ? $shipment->shipment_date->format('Y-m-d') : '',
            sanitizeExcelCell($shipment->salesOrder?->order_number ?? ''),
            sanitizeExcelCell($shipment->salesOrder?->customer?->company_name ?? ''),
            sanitizeExcelCell($shipment->transporter ?? ''),
            sanitizeExcelCell($shipment->vehicle_number ?? ''),
            sanitizeExcelCell($shipment->destination ?? ''),
            sanitizeExcelCell($shipment->freight_payment_type ?? ''),
            (float) $shipment->freight_amount,
            sanitizeExcelCell($shipment->status ?? ''),
        ];
    }

    public function title(): string
    {
        return 'Shipments';
    }
}
