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
    public const LIMIT = 10000;

    public static function read(UploadedFile $file): Generator
    {
        try {
            $path = $file->getRealPath();

            yield from match (strtolower($file->getClientOriginalExtension())) {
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
            $firstSheet = $reader->listWorksheetNames($path)[0] ?? null;
            if ($firstSheet === null) {
                return;
            }

            $reader->setLoadSheetsOnly($firstSheet);
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $reader->setReadFilter(new class implements IReadFilter
            {
                private array $rows = [1 => true];

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    try {
                        if (count($this->rows) <= ContactImportRows::LIMIT) {
                            $this->rows[$row] = true;
                        }

                        return isset($this->rows[$row]);
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                }
            });
            $book = $reader->load($path);

            try {
                $sheet = $book->getSheet(0);
                $rowNumber = 1;
                $row = [];
                foreach ($sheet->getCoordinates() as $coordinate) {
                    [$column, $nextRow] = Coordinate::coordinateFromString($coordinate);
                    if ((int) $nextRow !== $rowNumber) {
                        yield $rowNumber => $row;
                        $rowNumber = (int) $nextRow;
                        $row = [];
                    }

                    $cell = $sheet->getCell($coordinate);
                    // Use the saved result of a formula without evaluating workbook expressions.
                    $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    if ($value instanceof RichText) {
                        $value = $value->getPlainText();
                    }
                    $row[Coordinate::columnIndexFromString($column) - 1] = is_scalar($value) ? $value : null;
                }

                yield $rowNumber => $row;
            } finally {
                $book->disconnectWorksheets();
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
