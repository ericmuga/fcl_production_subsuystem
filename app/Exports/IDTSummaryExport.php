<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\FromCollection;

class IDTSummaryExport implements FromCollection, withHeadings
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
            ['Product Code', 'Product Description', 'Sent Weight', 'Received Weight', 'Sent Pieces', 'Received Pieces'];
    }
}
