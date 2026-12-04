<?php

// Ye file backend exceptions ko context ke saath log karna ke liye hai.

namespace App\Support;

use App\Exceptions\AiException;
use App\Exceptions\EnquiryApiException;
use App\Exceptions\MessagingException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

final class BackendExceptionLog
{
    private static ?WeakMap $logged = null;

    public static function write(Throwable $error, string $operation): void
    {
        try {
            if ($error instanceof ValidationException || $error instanceof ModelNotFoundException
                || ($error instanceof HttpExceptionInterface && $error->getStatusCode() < 500)
                || (($error instanceof AiException || $error instanceof EnquiryApiException || $error instanceof MessagingException)
                    && $error->status < 500)) {
                return;
            }

            try {
                self::$logged ??= new WeakMap;
                if (isset(self::$logged[$error])) {
                    return;
                }

                Log::error('Backend operation failed', [
                    'operation' => $operation,
                    'exception_type' => $error::class,
                    'line' => $error->getLine(),
                ]);
                self::$logged[$error] = true;
            } catch (Throwable $loggingError) {
                \App\Support\BackendExceptionLog::write($loggingError, __METHOD__);
                error_log('Backend exception could not be logged: '.$loggingError::class);
            }
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
