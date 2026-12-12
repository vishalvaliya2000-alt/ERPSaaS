<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class CustomersExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return Customer::query()->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Customer Code',
            'Company Name',
            'GSTIN',
            'Contact Person',
            'Phone',
            'Email',
            'City',
            'State',
            'Payment Terms',
            'Revenue',
            'Outstanding',
        ];
    }

    public function map(mixed $customer): array
    {
        return [
            sanitizeExcelCell($customer->customer_code),
            sanitizeExcelCell($customer->company_name),
            sanitizeExcelCell($customer->gst_number ?? ''),
            sanitizeExcelCell($customer->primary_contact_person ?? ''),
            sanitizeExcelCell($customer->primary_phone ?? ''),
            sanitizeExcelCell($customer->primary_email ?? ''),
            sanitizeExcelCell($customer->city ?? ''),
            sanitizeExcelCell($customer->state ?? ''),
            sanitizeExcelCell($customer->payment_terms_days.' Days'),
            (float) $customer->total_revenue,
            (float) $customer->outstanding_amount,
        ];
    }

    public function title(): string
    {
        return 'Customers';
    }
}
