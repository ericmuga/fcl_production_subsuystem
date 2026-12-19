<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class BreakingLinesExport implements FromCollection, WithHeadings
{
    private Collection $rows;

    public function __construct(Collection $rows)
    {
        $this->rows = $rows;
    }

    /**
     * @return \Illuminate\Support\Collection
     */
    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return
            [
                'Created DateTime', 'Sno', 'Item Code', 'Item Description', 'No. of Items', 'Net Weight', 'Product Type', 'Process Code',  'Return Entry', 'Recorded By'
            ];
    }
}
