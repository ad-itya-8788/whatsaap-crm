<?php

// Ye file contact matching ke liye phone numbers normalize karna ke liye hai.

namespace App\Support;

class Phone
{
    public static function normalize(?string $phone): ?string
    {
        try {
            if (! $phone) {
                return null;
            }

            $digits = preg_replace('/\D+/', '', $phone);

            if (preg_match('/^00[1-9][0-9]{7,14}$/D', $digits)) {
                $digits = substr($digits, 2);
            }

            return $digits ?: null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function hasNumberFormat(string $value): bool
    {
        try {
            return preg_match('/^\+?[0-9().\p{Zs}\p{Pd}]+$/uD', $value) === 1;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function isPlaceholderName(?string $name, ?string $phone): bool
    {
        try {
            $name = trim((string) $name);
            $digits = self::normalize($phone);

            return $digits !== null && self::hasNumberFormat($name) && self::normalize($name) === $digits;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
