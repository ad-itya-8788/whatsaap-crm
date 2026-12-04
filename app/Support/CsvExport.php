<?php

// Ye file CRM records ko CSV mein format karna ke liye hai.

namespace App\Support;

class CsvExport
{
    public static function writeRow($stream, array $row): void
    {
        try {
            $cells = array_map(static function ($cell) {
                try {
                    if (is_string($cell) && preg_match('/^(?:[\t\r\n]|[\s\p{Z}\x{FEFF}]*[=+\-@＝＋－＠])/u', $cell)) {
                        return "'".$cell;
                    }

                    return $cell;
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            }, $row);

            fputcsv($stream, $cells, escape: '');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
