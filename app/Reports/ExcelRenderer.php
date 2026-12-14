<?php

namespace App\Reports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Rapport en Excel modifiable : les montants restent des nombres, avec un format d'affichage. */
final class ExcelRenderer
{
    public function render(Report $report): string
    {
        $book = new Spreadsheet;
        $book->getProperties()->setTitle($report->title)->setCreator(config('app.name'));
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', $report->title), 0, 31));
        $sheet->getPageSetup()->setOrientation($report->landscape ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)->setFitToHeight(0);

        $r = 1;
        $sheet->setCellValue([1, $r], $report->title);
        $sheet->getStyle([1, $r])->getFont()->setBold(true)->setSize(14);
        $r += 2;

        foreach ($report->meta as $label => $value) {
            $sheet->setCellValue([1, $r], $label);
            $sheet->setCellValueExplicit([2, $r], $value, DataType::TYPE_STRING);
            $sheet->getStyle([1, $r])->getFont()->setBold(true);
            $r++;
        }
        foreach ($report->notices as $notice) {
            $r++;
            $sheet->setCellValue([1, $r], $notice);
            $sheet->getStyle([1, $r])->getFont()->setBold(true)->getColor()->setRGB('B45309');
        }
        $r += 2;

        $maxCols = 2;
        foreach ($report->tables as $table) {
            $maxCols = max($maxCols, count($table->columns));
            $sheet->setCellValue([1, $r], $table->title);
            $sheet->getStyle([1, $r])->getFont()->setBold(true)->setSize(12);
            $r++;

            foreach ($table->columns as $c => $column) {
                $sheet->setCellValue([$c + 1, $r], $column->label);
            }
            $last = count($table->columns);
            $header = $sheet->getStyle([1, $r, $last, $r]);
            $header->getFont()->setBold(true);
            $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
            $header->getAlignment()->setWrapText(true);
            $r++;

            foreach ($table->rows as $row) {
                $this->writeRow($sheet, $table, $row, $r++);
            }
            if ($table->footer !== null) {
                $this->writeRow($sheet, $table, $table->footer, $r);
                $sheet->getStyle([1, $r, $last, $r])->getFont()->setBold(true);
                $sheet->getStyle([1, $r, $last, $r])->getBorders()->getTop()->setBorderStyle('thin');
                $r++;
            }
            if ($table->note) {
                $sheet->setCellValue([1, $r], $table->note);
                $sheet->getStyle([1, $r])->getFont()->setItalic(true);
                $r++;
            }
            $r += 2;
        }

        for ($c = 1; $c <= $maxCols; $c++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'aci-report');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function writeRow($sheet, Table $table, array $row, int $r): void
    {
        foreach ($table->columns as $c => $column) {
            $value = $row[$c] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($column->numeric() && is_numeric((string) $value)) {
                $sheet->setCellValueExplicit([$c + 1, $r], (float) (string) $value, DataType::TYPE_NUMERIC);
                if ($format = CellFormatter::excelFormat($column)) {
                    $sheet->getStyle([$c + 1, $r])->getNumberFormat()->setFormatCode($format);
                }
            } else {
                $sheet->setCellValueExplicit([$c + 1, $r], (string) $value, DataType::TYPE_STRING);
            }
        }
    }
}
