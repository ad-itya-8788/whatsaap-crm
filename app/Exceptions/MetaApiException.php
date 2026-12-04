<?php

// Ye file Meta API ki error details ke liye hai.

namespace App\Exceptions;

use RuntimeException;

class MetaApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $httpStatus,
        public bool $acceptanceUnknown = false,
        public ?int $providerCode = null,
        public ?string $providerDetails = null,
    ) {
        try {
            parent::__construct($message);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
