<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class ProductsExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping, WithTitle
{
    public function query(): Builder
    {
        return Product::with('category')->orderBy('id');
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function headings(): array
    {
        return [
            'Product Code',
            'Product Name',
            'Category',
            'UOM',
            'Standard Rate',
            'HSN Code',
            'Active',
        ];
    }

    public function map(mixed $product): array
    {
        return [
            sanitizeExcelCell($product->product_code),
            sanitizeExcelCell($product->product_name),
            sanitizeExcelCell($product->category->name ?? 'Dehydrated'),
            sanitizeExcelCell($product->uom),
            (float) $product->standard_rate,
            sanitizeExcelCell($product->hsn_code),
            $product->is_active ? 'Yes' : 'No',
        ];
    }

    public function title(): string
    {
        return 'Products';
    }
}
