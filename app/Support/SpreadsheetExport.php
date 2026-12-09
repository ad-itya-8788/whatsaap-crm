<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SpreadsheetExport
{
    private const STATUS_COLORS = [
        'sent' => ['DBEAFE', '1E40AF'],
        'delivered' => ['DCFCE7', '166534'],
        'read' => ['CCFBF1', '115E59'],
        'replied' => ['CCFBF1', '115E59'],
        'completed' => ['DCFCE7', '166534'],
        'active' => ['DCFCE7', '166534'],
        'failed' => ['FEE2E2', '991B1B'],
        'rejected' => ['FEE2E2', '991B1B'],
        'pending' => ['FEF3C7', '92400E'],
        'queued' => ['FEF3C7', '92400E'],
        'processing' => ['FEF3C7', '92400E'],
        'accepted' => ['FEF3C7', '92400E'],
        'skipped' => ['F1F5F9', '334155'],
    ];

    // CSV callers keep their existing format, and the UI can request a styled workbook.
    public static function download(string $filename, string $sheetName, callable $writeRows, bool $excel): StreamedResponse
    {
        if ($excel) {
            return self::workbook($filename, [$sheetName => $writeRows]);
        }

        return response()->streamDownload(function () use ($writeRows): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('Unable to open the CSV export stream.');
            }
            try {
                $writeRows(fn (array $row) => CsvExport::writeRow($stream, $row));
            } finally {
                fclose($stream);
            }
        }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public static function workbook(string $filename, array $sheets, ?callable $decorate = null): StreamedResponse
    {
        return response()->streamDownload(function () use ($sheets, $decorate): void {
            self::save('php://output', $sheets, $decorate);
        }, $filename.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public static function save(string $destination, array $sheets, ?callable $decorate = null): void
    {
        $workbook = new Spreadsheet();
        try {
            $workbook->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11)->getColor()->setRGB('172B2A');
            foreach ($sheets as $name => $writeRows) {
                $sheet = $name === array_key_first($sheets) ? $workbook->getActiveSheet() : $workbook->createSheet();
                self::fillSheet($sheet, $name, $writeRows);
            }
            $workbook->setActiveSheetIndex(0);
            if ($decorate) {
                $decorate($workbook);
            }
            (new Xlsx($workbook))->setPreCalculateFormulas(false)->setIncludeCharts($decorate !== null)->save($destination);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private static function fillSheet(Worksheet $sheet, string $name, callable $writeRows): void
    {
        $sheet->setTitle($name);
        $sheet->getTabColor()->setRGB('11824C');
        $sheet->setShowGridlines(false)->freezePane('A2');
        $rowNumber = 0;
        $widths = [];
        $statusColumn = null;
        $writeRows(function (array $row) use ($sheet, &$rowNumber, &$widths, &$statusColumn): void {
            $rowNumber++;
            foreach (array_values($row) as $index => $value) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                if ($rowNumber === 1 && strtolower(trim((string) $value)) === 'status') {
                    $statusColumn = $column;
                }
                if ($value !== null) {
                    $type = is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC
                        : (is_bool($value) ? DataType::TYPE_BOOL : DataType::TYPE_STRING);
                    // User-provided values remain literal text, even if they start with a formula character.
                    $sheet->setCellValueExplicit($column.$rowNumber, $value, $type);
                }
                $widths[$column] = max($widths[$column] ?? 11, min(49, mb_strwidth((string) $value) + 3));
            }
        });

        if ($rowNumber === 0 || !$widths) {
            return;
        }
        $lastColumn = array_key_last($widths);
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '075E43']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
            $label = strtolower(trim((string) $sheet->getCell($column.'1')->getValue()));
            if (in_array($label, ['phone', 'phone_number'], true)) {
                $sheet->getStyle($column.':'.$column)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }
        }
        if ($rowNumber < 2) {
            return;
        }
        $sheet->setAutoFilter('A1:'.$lastColumn.$rowNumber);
        $band = new Conditional();
        $band->setConditionType(Conditional::CONDITION_EXPRESSION)->addCondition('MOD(ROW(),2)=0');
        $band->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAF5EF');
        foreach ($widths as $column => $width) {
            $range = $column.'2:'.$column.$rowNumber;
            $rules = [];
            if ($column === $statusColumn) {
                foreach (self::STATUS_COLORS as $status => [$background, $foreground]) {
                    $rule = new Conditional();
                    $rule->setConditionType(Conditional::CONDITION_CELLIS)->setOperatorType(Conditional::OPERATOR_EQUAL)
                        ->addCondition('"'.$status.'"')->setStopIfTrue(true);
                    $rule->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($background);
                    $rule->getStyle()->getFont()->setBold(true)->getColor()->setRGB($foreground);
                    $rules[] = $rule;
                }
            }
            $sheet->getStyle($range)->setConditionalStyles([...$rules, $band]);
            if ($width >= 49) {
                $sheet->getStyle($range)->getAlignment()->setWrapText(true);
            }
        }
    }
}
