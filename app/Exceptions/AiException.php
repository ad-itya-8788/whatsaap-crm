<?php

// Ye file AI operation ki error details ke liye hai.

namespace App\Exceptions;

use RuntimeException;

class AiException extends RuntimeException
{
    public function __construct(string $message, public int $status = 422, public ?string $key = null)
    {
        try {
            parent::__construct($message);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
