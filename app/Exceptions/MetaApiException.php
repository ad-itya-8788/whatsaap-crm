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
        public ?int $providerSubcode = null,
        public ?string $providerUserTitle = null,
        public ?string $providerUserMessage = null,
        public ?string $providerTraceId = null,
    ) {
        try {
            parent::__construct($message);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function templateError(): array
    {
        return [
            'http_status' => $this->httpStatus,
            'code' => $this->providerCode,
            'subcode' => $this->providerSubcode,
            'message' => self::safeTemplateText($this->getMessage()),
            'user_title' => self::safeTemplateText($this->providerUserTitle),
            'user_message' => self::safeTemplateText($this->providerUserMessage),
            'details' => self::safeTemplateText($this->providerDetails),
            'fbtrace_id' => $this->providerTraceId && preg_match('/\A[A-Za-z0-9_-]{6,64}\z/', $this->providerTraceId)
                ? $this->providerTraceId : null,
        ];
    }

    public static function safeTemplateText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = preg_replace([
            '~https?://[^\s"\x27<>]+~i',
            '~\b(?:bearer|oauth|access[_ -]?token|api[_ -]?key|password|secret)\s*[:=]?\s*["\x27]?[^\s",;]+~i',
            '~\b(?:EAA[A-Za-z0-9_-]+|wacrm_live_[A-Za-z0-9_-]+|[0-9]+::\S+|[A-Za-z0-9_-]{32,})\b~',
            '~[\w.%+-]+@[\w.-]+\.[A-Za-z]{2,}|\+?\b\d{8,}\b~',
            '~[\x00-\x1f\x7f]~',
        ], ['[URL]', '[credential]', '[value]', '[redacted]', ' '], $value);

        return mb_substr(trim($value), 0, 500);
    }
}
