<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class InvoicesExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return Invoice::with(['customer', 'creditDebitNotes'])->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Invoice No.',
            'Invoice Date',
            'Customer',
            'Due Date',
            'Invoice Amount',
            'Amount Received',
            'Balance Due',
            'Status',
        ];
    }

    public function map(mixed $invoice): array
    {
        return [
            sanitizeExcelCell($invoice->invoice_number),
            $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : '',
            sanitizeExcelCell($invoice->customer->company_name ?? ''),
            $invoice->due_date ? $invoice->due_date->format('Y-m-d') : '',
            (float) $invoice->total_amount,
            (float) $invoice->amount_received,
            (float) $invoice->adjusted_balance_due,
            sanitizeExcelCell($invoice->status),
        ];
    }

    public function title(): string
    {
        return 'Invoices';
    }
}
