<?php

// Ye file message operation ki error details ke liye hai.

namespace App\Exceptions;

use App\Models\Message;
use RuntimeException;

class MessagingException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $status = 422,
        public ?Message $failedMessage = null,
        public ?string $errorCode = null,
    ) {
        try {
            parent::__construct($message);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
