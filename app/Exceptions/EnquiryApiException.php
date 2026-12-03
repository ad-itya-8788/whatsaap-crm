<?php

namespace App\Exceptions;

use RuntimeException;

class EnquiryApiException extends RuntimeException
{
    public function __construct(public string $errorCode, string $message, public int $status = 422, public array $fields = [])
    {
        parent::__construct($message);
    }

    public function responseError(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage()]
            + ($this->fields ? ['fields' => $this->fields] : []);
    }
}
