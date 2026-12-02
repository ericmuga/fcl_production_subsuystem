<?php

namespace App\Services\Combined;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Combined recipes for adoption: "To" (the combined recipe lines) and "From" (the recipe lines they come from).
 * Each To quantity is a formula on its From row, and each From row links back, so either sheet can be checked against
 * the other. "Review" lists what needs a decision first.
 */
class CombinedWorkbook
{
    private const TO = ['Combined Recipe', 'Status', 'Output Item', 'Output Description', 'Output UOM', 'Batch Size', 'Output Location',
        'Line No', 'Input Item', 'Input Description', 'Input UOM', 'Input Qty Per Batch', 'Input Location', 'From Process', 'Scales With',
        'Stuffing Mass', 'Replaces Item', 'Steps Combined', 'From Row'];
    private const FROM = ['Combined Recipe', 'Status', 'Seq', 'Source Table', 'Source ID', 'Process', 'Recipe', 'Output Item', 'Batch Size',
        'Output Location', 'Input Item', 'Input Description', 'Input UOM', 'Input Qty Per', 'Input Location', 'Folded Into Row',
        'Factor', 'Qty In Combined', 'Used As', 'To Row'];
    private const USED_AS = ['used' => 'Combined line', 'folded' => 'Replaced by its recipe', 'duplicate' => 'Repeated line, not used'];
    private const BASIS = ['mass' => 'Weighed at stuffing', 'input' => 'Stuffing weight', 'output' => 'Packed weight'];

    public function save(array $recipes, string $path): void
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $to = $book->getActiveSheet()->setTitle('To');
        $from = $book->createSheet()->setTitle('From');
        $review = $book->createSheet()->setTitle('Review');

        // Row numbers first: the two sheets point at each other.
        $toRow = $fromRow = [];
        $t = $f = 2;
        foreach ($recipes as $r) {
            foreach ($r['lines'] as $l) {
                $toRow[$r['code']][$l['line_no']] = $t++;
            }
            foreach ($r['sources'] as $s) {
                $fromRow[$r['code']][$s['seq']] = $f++;
            }
        }

        $this->header($to, self::TO);
        $this->header($from, self::FROM);
        foreach ($recipes as $r) {
            $code = $r['code'];
            $seqOf = [];
            foreach ($r['sources'] as $s) {
                $row = $fromRow[$code][$s['seq']];
                $parent = $s['parent_seq'] ? $fromRow[$code][$s['parent_seq']] : null;
                $target = $s['to_line_no'] ? $toRow[$code][$s['to_line_no']] : null;
                if ($target) {
                    $seqOf[$s['to_line_no']] = $row;
                }
                $this->row($from, $row, [$code, $r['status'], $s['seq'], $r['source_table'], $s['source_id'], $s['process'], $s['recipe'],
                    $s['output_item'], (float) $s['batch_size'], $s['output_location'], $s['input_item'], $s['description'], $s['uom'],
                    (float) $s['qty_per'], $s['location_code'], $parent,
                    $parent ? "=Q{$parent}*N{$parent}/I{$row}" : 1,
                    $s['used_as'] === 'duplicate' ? 0 : "=N{$row}*Q{$row}", self::USED_AS[$s['used_as']], $target],
                    [1, 2, 4, 6, 7, 8, 10, 11, 12, 13, 15, 19]);
                $this->link($from, "P{$row}", $parent ? "'From'!A{$parent}" : null);
                $this->link($from, "T{$row}", $target ? "'To'!A{$target}" : null);
            }
            foreach ($r['lines'] as $l) {
                $row = $toRow[$code][$l['line_no']];
                $src = $seqOf[$l['line_no']];
                $this->row($to, $row, [$code, $r['status'], $r['packed_item'], $r['description'], $r['uom'], (float) $r['batch_size'],
                    $r['location_code'], $l['line_no'], $l['input_item'], $l['description'], $l['uom'], "=From!R{$src}", $l['location_code'],
                    $l['process'], self::BASIS[$l['basis']], $r['mass_item'], $r['filled_item'], $r['steps'], $src],
                    [1, 2, 3, 4, 5, 7, 9, 10, 11, 13, 14, 15, 16, 17, 18]);
                $this->link($to, "S{$row}", "'From'!A{$src}");
            }
        }
        $to->getStyle('L2:L' . max(2, $t - 1))->getNumberFormat()->setFormatCode('0.00000');
        $from->getStyle('Q2:R' . max(2, $f - 1))->getNumberFormat()->setFormatCode('0.00000');
        $this->finish($to, count(self::TO), $t - 1);
        $this->finish($from, count(self::FROM), $f - 1);

        $this->review($review, $recipes, $toRow);
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private function review(Worksheet $sheet, array $recipes, array $toRow): void
    {
        $notes = [
            ['Combined quantity = source quantity x factor. Factor of a step = factor of the line it replaces x that line\'s quantity / the step\'s batch size (From, columns Q and R).'],
            ['Status: ok = used by WMS once combined orders are switched on. review = needs a recipe decision first. excluded = on the existing order generation exclusion list.'],
            ['Built from ' . ($recipes[0]['source_table'] ?? '-') . ' on ' . now()->format('j M Y H:i') . '. Recipes: '
                . collect($recipes)->countBy('status')->map(fn($n, $s) => "{$n} {$s}")->implode(', ') . '.'],
        ];
        foreach ($notes as $i => $n) {
            $sheet->setCellValueExplicit('A' . ($i + 1), $n[0], DataType::TYPE_STRING);
        }
        $head = count($notes) + 2;
        $this->header($sheet, ['Combined Recipe', 'Status', 'Output Item', 'Output Description', 'Output Location', 'Steps Combined', 'What To Check', 'To Row'], $head);
        $row = $head + 1;
        $order = ['review' => 0, 'excluded' => 1, 'ok' => 2];
        foreach (collect($recipes)->filter(fn($r) => $r['issues'])->sortBy(fn($r) => $order[$r['status']] . $r['code']) as $r) {
            $target = $r['lines'] ? $toRow[$r['code']][$r['lines'][0]['line_no']] : null;
            $this->row($sheet, $row, [$r['code'], $r['status'], $r['packed_item'], $r['description'], $r['location_code'], $r['steps'], $r['issues'], $target],
                [1, 2, 3, 4, 5, 6, 7]);
            $this->link($sheet, "H{$row}", $target ? "'To'!A{$target}" : null);
            $row++;
        }
        $this->finish($sheet, 8, $row - 1, $head);
    }

    private function header(Worksheet $sheet, array $names, int $row = 1): void
    {
        foreach ($names as $i => $name) {
            $sheet->setCellValueByColumnAndRow($i + 1, $row, $name);
        }
        $style = $sheet->getStyleByColumnAndRow(1, $row, count($names), $row);
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1C5CAB');
    }

    /** $text: columns kept as text. Excel would read a recipe code such as 1230E05 as a number. */
    private function row(Worksheet $sheet, int $row, array $values, array $text): void
    {
        $text = array_flip($text);
        foreach ($values as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            isset($text[$i + 1]) ? $sheet->setCellValueExplicitByColumnAndRow($i + 1, $row, (string) $v, DataType::TYPE_STRING)
                : $sheet->setCellValueByColumnAndRow($i + 1, $row, $v);
        }
    }

    private function link(Worksheet $sheet, string $cell, ?string $target): void
    {
        if ($target) {
            $sheet->getCell($cell)->getHyperlink()->setUrl('sheet://' . $target);
            $sheet->getStyle($cell)->getFont()->setUnderline(true)->getColor()->setRGB('1C5CAB');
        }
    }

    private function finish(Worksheet $sheet, int $cols, int $last, int $head = 1): void
    {
        for ($c = 1; $c <= $cols; $c++) {
            $title = (string) $sheet->getCellByColumnAndRow($c, $head)->getValue();
            $wide = strpos($title, 'Description') !== false || strpos($title, 'Steps') !== false || strpos($title, 'Check') !== false;
            $sheet->getColumnDimensionByColumn($c)->setWidth($wide ? 42 : max(12, strlen($title) + 3));
        }
        $sheet->getColumnDimension('A')->setWidth(26);
        $sheet->freezePane('B' . ($head + 1));
        $sheet->setAutoFilterByColumnAndRow(1, $head, $cols, max($head, $last));
    }
}
