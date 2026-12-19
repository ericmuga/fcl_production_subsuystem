<?php

namespace App\Exports;

use App\Http\Controllers\BcRecipeController;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/** The filtered copy of the recipes in BC: Recipes, Lines and About sheets, headed with BC's field names. */
class BcRecipesExport implements Export, WithMultipleSheets
{
    private $filters;
    private $refresh;

    public function __construct(array $filters, $refresh)
    {
        $this->filters = $filters;
        $this->refresh = $refresh;
    }

    public function sheets(): array
    {
        $recipes = BcRecipeController::recipes($this->filters)->orderBy('r.item_no')->orderBy('r.location_code')->orderBy('r.variant_code')->get()
            ->map(fn($r) => [$r->item_no, $r->item_description, $r->location_code, $r->variant_code, $r->source, $r->replenishment,
                $r->item_blocked ? 'Yes' : 'No', $r->base_unit, $r->bom_no, $r->bom_description, $r->bom_status, $r->version_code,
                $r->version_description, $r->starting_date, $r->unit_of_measure, (int) $r->line_count, $r->routing_no])->all();
        $lines = BcRecipeController::lines($this->filters)->get()
            ->map(fn($l) => [$l->item_no, $l->item_description, $l->item_location, $l->item_variant, $l->bom_no, $l->version_code, $l->bom_unit,
                (int) $l->line_no, $l->type, $l->component_no, $l->description, $l->variant_code, $l->unit_of_measure, (float) $l->quantity_per,
                (float) $l->scrap_percent, $l->location_code, $l->routing_link_code, $l->position, $l->starting_date, $l->ending_date])->all();

        $shown = array_filter($this->filters, fn($v, $k) => $v !== '' && $k !== 'view', ARRAY_FILTER_USE_BOTH);
        $about = [
            ['Copied from BC', $this->refresh ? $this->refresh->source : 'never refreshed'],
            ['Refreshed at', $this->refresh ? (string) $this->refresh->refreshed_at : ''],
            ['Refreshed by', $this->refresh ? (string) $this->refresh->refreshed_by : ''],
            ['Downloaded at', now()->toDateTimeString()],
            ['Filters', $shown ? urldecode(http_build_query($shown, '', ', ')) : 'none'],
            ['', ''],
            ['Which BOM', "The stockkeeping unit's BOM where it has one (Location Code filled), otherwise the item card's (Location Code blank)."],
            ['Which version', 'The certified version with the latest starting date up to the refresh date; Version Code blank = the BOM itself.'],
            ['Which lines', 'Lines valid on the refresh date. Quantity per is per Unit of Measure Code of the BOM (Recipes sheet).'],
        ];

        return [
            new BcRecipesSheet('Recipes', ['Item No.', 'Description', 'Location Code', 'Variant Code', 'BOM from', 'Replenishment System', 'Blocked',
                'Base Unit of Measure', 'Production BOM No.', 'BOM Description', 'BOM Status', 'Version Code', 'Version Description',
                'Starting Date', 'Unit of Measure Code', 'Lines', 'Routing No.'], $recipes, ['P']),
            new BcRecipesSheet('Lines', ['Item No.', 'Item Description', 'Item Location Code', 'Item Variant Code', 'Production BOM No.', 'Version Code',
                'BOM Unit of Measure', 'Line No.', 'Type', 'No.', 'Description', 'Variant Code', 'Unit of Measure Code', 'Quantity per',
                'Scrap %', 'Location Code', 'Routing Link Code', 'Position', 'Starting Date', 'Ending Date'], $lines, ['H', 'N', 'O']),
            new BcRecipesSheet('About', ['Item', 'Value'], $about, []),
        ];
    }
}

/** One sheet. Codes stay text (1230E05 is not a number); only the listed columns are numbers. */
class BcRecipesSheet extends DefaultValueBinder implements FromArray, WithHeadings, WithTitle, WithCustomValueBinder, WithEvents, ShouldAutoSize
{
    private $title;
    private $headings;
    private $rows;
    private $numeric;

    public function __construct(string $title, array $headings, array $rows, array $numeric)
    {
        $this->title = $title;
        $this->headings = $headings;
        $this->rows = $rows;
        $this->numeric = $numeric;
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if ($cell->getRow() > 1 && $value !== null && $value !== '' && !in_array($cell->getColumn(), $this->numeric, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            $last = $sheet->getHighestColumn();
            $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
            $sheet->freezePane('A2');
            if ($this->title !== 'About') {
                $sheet->setAutoFilter("A1:{$last}" . max(2, count($this->rows) + 1));
            }
            foreach ($this->numeric as $col) {
                $sheet->getStyle("{$col}2:{$col}" . max(2, count($this->rows) + 1))->getNumberFormat()->setFormatCode('#,##0.#####');
            }
            // The package sets this binder for the whole process and leaves it; later workbooks would get formulas as text.
            Cell::setValueBinder(new DefaultValueBinder());
        }];
    }
}
