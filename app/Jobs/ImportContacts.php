<?php

namespace App\Jobs;

use App\Services\ContactImportService;
use App\Support\BackendExceptionLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportContacts implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $importId) {}

    public function handle(ContactImportService $imports): void
    {
        $imports->process($this->importId);
    }

    public function failed(Throwable $error): void
    {
        BackendExceptionLog::write($error, __METHOD__);
        app(ContactImportService::class)->fail($this->importId);
    }
}
