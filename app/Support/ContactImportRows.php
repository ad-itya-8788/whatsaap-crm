<?php

// Ye file contact import rows read aur prepare karna ke liye hai.

namespace App\Support;

use Generator;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use SplFileObject;

class ContactImportRows
{
    private const ROWS_PER_CHUNK = 2000;

    public static function read(UploadedFile $file): Generator
    {
        try {
            yield from self::readPath($file->getRealPath(), strtolower($file->getClientOriginalExtension()));
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function readPath(string $path, string $extension): Generator
    {
        try {
            yield from match (strtolower($extension)) {
                'xls' => self::spreadsheetRows($path, new Xls),
                'xlsx' => self::spreadsheetRows($path, new Xlsx),
                default => self::csvRows($path),
            };
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private static function csvRows(string $path): Generator
    {
        try {
            $csv = new SplFileObject($path);
            if ($csv->fread(3) !== "\xEF\xBB\xBF") {
                $csv->rewind();
            }

            $headerStart = $csv->ftell();
            foreach ([',', ';', "\t"] as $delimiter) {
                $csv->fseek($headerStart);
                $header = $csv->fgetcsv($delimiter, '"', '');
                if (! is_array($header) || ! in_array('phone', array_map(fn ($cell) => strtolower(trim((string) $cell)), $header), true)) {
                    continue;
                }

                yield 1 => $header;

                $rowNumber = 1;
                while (! $csv->eof()) {
                    $row = $csv->fgetcsv($delimiter, '"', '');
                    if (is_array($row)) {
                        yield ++$rowNumber => $row;
                    }
                }

                return;
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private static function spreadsheetRows(string $path, Xls|Xlsx $reader): Generator
    {
        try {
            $sheetInfo = $reader->listWorksheetInfo($path)[0] ?? null;
            if ($sheetInfo === null) {
                return;
            }

            $reader->setLoadSheetsOnly($sheetInfo['worksheetName']);
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);

            $filter = new class implements IReadFilter
            {
                public int $start = 1;
                public int $end = 1;

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row >= $this->start && $row <= $this->end;
                }
            };
            $reader->setReadFilter($filter);

            for ($start = 1; $start <= max(1, $sheetInfo['totalRows']); $start += self::ROWS_PER_CHUNK) {
                $filter->start = $start;
                $filter->end = $start + self::ROWS_PER_CHUNK - 1;
                $book = $reader->load($path);
                try {
                    $sheet = $book->getSheet(0);
                    $rowNumber = $start;
                    $row = [];
                    foreach ($sheet->getCoordinates() as $coordinate) {
                        [$column, $nextRow] = Coordinate::coordinateFromString($coordinate);
                        if ((int) $nextRow !== $rowNumber) {
                            if ($row !== [] || $rowNumber === 1) {
                                yield $rowNumber => $row;
                            }
                            $rowNumber = (int) $nextRow;
                            $row = [];
                        }

                        $cell = $sheet->getCell($coordinate);
                        // Read saved formula results without evaluating workbook expressions.
                        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                        if ($value instanceof RichText) {
                            $value = $value->getPlainText();
                        }
                        $row[Coordinate::columnIndexFromString($column) - 1] = is_scalar($value) ? $value : null;
                    }

                    if ($row !== [] || $rowNumber === 1) {
                        yield $rowNumber => $row;
                    }
                } finally {
                    $book->disconnectWorksheets();
                }
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
