<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Quotation;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class QuotationsExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return Quotation::with('customer')->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Quotation No.',
            'Quotation Date',
            'Valid Until',
            'Recipient / Company',
            'Subtotal',
            'Tax Rate %',
            'Tax Amount',
            'Total Amount',
            'Payment Terms',
            'Status',
        ];
    }

    public function map(mixed $quotation): array
    {
        return [
            sanitizeExcelCell($quotation->quotation_number),
            $quotation->quotation_date ? $quotation->quotation_date->format('Y-m-d') : '',
            $quotation->valid_until ? $quotation->valid_until->format('Y-m-d') : '',
            sanitizeExcelCell($quotation->customer->company_name ?? $quotation->recipient_company ?? ''),
            (float) $quotation->subtotal,
            (float) $quotation->tax_rate,
            (float) $quotation->tax_amount,
            (float) $quotation->total_amount,
            sanitizeExcelCell($quotation->payment_terms ?? ''),
            sanitizeExcelCell($quotation->status ?? ''),
        ];
    }

    public function title(): string
    {
        return 'Quotations';
    }
}
