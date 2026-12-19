<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Demand per section: one sheet per item with plan and fulfilment, one with the products each quantity is for. */
class DemandExport implements Export, WithMultipleSheets
{
    private $plan;
    private $done;

    public function __construct(array $plan, array $done)
    {
        $this->plan = $plan;
        $this->done = $done;
    }

    public function sheets(): array
    {
        $items = $products = [];
        foreach ($this->plan as $r) {
            $done = isset($this->done[$r['section']]) ? (float) ($this->done[$r['section']][$r['item']] ?? 0) : null;
            $items[] = [$r['section'], $r['item'], $r['description'], $r['location'], $r['uom'], $r['qty'], $done ?? 'not captured'];
            foreach ($r['for'] as $product => $qty) {
                $products[] = [$r['section'], $r['item'], $r['description'], $r['location'], $product, $r['uom'], round($qty, 3)];
            }
        }
        return [
            $this->sheet('Plan and fulfilment', ['Section', 'Item', 'Description', 'Location', 'UOM', 'Plan', 'Done'], $items),
            $this->sheet('By product', ['Section', 'Item', 'Description', 'Location', 'For product', 'UOM', 'Plan'], $products),
        ];
    }

    private function sheet(string $title, array $headings, array $rows)
    {
        return new class($title, $headings, $rows) implements FromArray, WithHeadings, WithTitle, ShouldAutoSize {
            private $data;

            public function __construct(...$data)
            {
                $this->data = $data;
            }

            public function title(): string
            {
                return $this->data[0];
            }

            public function headings(): array
            {
                return $this->data[1];
            }

            public function array(): array
            {
                return $this->data[2];
            }
        };
    }
}
