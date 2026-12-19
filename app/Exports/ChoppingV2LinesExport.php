<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\FromCollection;

class ChoppingV2LinesExport implements FromCollection, WithHeadings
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
                'Serial No','Run Id', 'Recipe Name', 'item Code', 'Item Name', 'Item Type', 'Weight', 'Batch No', 'Timestamp'
            ];
    }
}
