<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\CreditDebitNote;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class CreditDebitNotesExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return CreditDebitNote::with(['customer', 'invoice'])->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Note No.',
            'Note Type',
            'Note Date',
            'Customer',
            'Invoice No.',
            'Reason',
            'Subtotal',
            'Tax Amount',
            'Total Amount',
            'Status',
        ];
    }

    public function map(mixed $note): array
    {
        return [
            sanitizeExcelCell($note->note_number),
            sanitizeExcelCell($note->note_type ?? ''),
            $note->note_date ? $note->note_date->format('Y-m-d') : '',
            sanitizeExcelCell($note->customer?->company_name ?? ''),
            sanitizeExcelCell($note->invoice?->invoice_number ?? $note->original_invoice_number ?? ''),
            sanitizeExcelCell($note->reason ?? ''),
            (float) $note->subtotal,
            (float) $note->tax_amount,
            (float) $note->total_amount,
            sanitizeExcelCell($note->status ?? ''),
        ];
    }

    public function title(): string
    {
        return 'Credit Debit Notes';
    }
}
