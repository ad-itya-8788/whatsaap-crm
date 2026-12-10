<?php

// Ye helper sensitive details ke bina backend errors log karta hai.

namespace App\Support;

use App\Exceptions\AiException;
use App\Exceptions\EnquiryApiException;
use App\Exceptions\MessagingException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

final class BackendExceptionLog
{
    private static ?WeakMap $logged = null;

    // Unexpected error ka type aur operation log karta hai, ek exception ke liye ek baar.
    public static function write(Throwable $error, string $operation): void
    {
        try {
            if ($error instanceof ValidationException || $error instanceof ModelNotFoundException
                || ($error instanceof HttpExceptionInterface && $error->getStatusCode() < 500)
                || (($error instanceof AiException || $error instanceof EnquiryApiException || $error instanceof MessagingException)
                    && $error->status < 500)) {
                return;
            }

            self::$logged ??= new WeakMap;
            if (isset(self::$logged[$error])) {
                return;
            }

            self::$logged[$error] = true;
            Log::error('Backend operation failed', [
                'operation' => $operation,
                'exception_type' => $error::class,
                'file' => basename($error->getFile()),
                'line' => $error->getLine(),
                ...($error instanceof QueryException ? ['sqlstate' => $error->errorInfo[0] ?? null] : []),
            ]);
        } catch (Throwable $loggingError) {
            error_log('Backend exception could not be logged: '.$loggingError::class);
        }
    }
}
