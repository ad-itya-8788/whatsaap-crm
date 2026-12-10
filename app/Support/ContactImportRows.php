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
use RuntimeException;
use SplFileObject;
use ZipArchive;

class ContactImportRows
{
    private const ROWS_PER_CHUNK = 2000;
    private const MAX_DATA_ROWS = 10000;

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
            $extension = strtolower($extension);
            if ($extension === 'xlsx') {
                self::validateWorkbookArchive($path);
            }

            yield from match ($extension) {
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

                $dataStart = $csv->ftell();
                $rows = 0;
                while (! $csv->eof()) {
                    $row = $csv->fgetcsv($delimiter, '"', '');
                    if (is_array($row) && $row !== [null] && ++$rows > self::MAX_DATA_ROWS) {
                        throw new RuntimeException('Contact imports support up to 10,000 data rows.');
                    }
                }
                $csv->fseek($dataStart);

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
            if ($sheetInfo['totalRows'] > self::MAX_DATA_ROWS + 1) {
                throw new RuntimeException('Contact imports support up to 10,000 data rows.');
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

    private static function validateWorkbookArchive(string $path): void
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Unable to open the Excel workbook.');
        }

        try {
            $remaining = 32 * 1024 * 1024;
            if ($archive->numFiles > 1024) {
                throw new RuntimeException('The Excel workbook contains too many files.');
            }

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if ($entry === false || ($remaining -= $entry['size']) < 0) {
                    throw new RuntimeException('The Excel workbook is too large after decompression.');
                }
            }
        } finally {
            $archive->close();
        }
    }
}
