<?php

namespace App\Jobs;

use App\Services\SuperAdmin\OrganizationReportFiles;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GenerateOrganizationReport implements ShouldQueue
{
    use Queueable;

    public $timeout = 90;
    public $tries = 1;
    public $failOnTimeout = true;

    public function __construct(public readonly string $exportId) {}

    public function handle(OrganizationReportFiles $files): void
    {
        $files->generate($this->exportId);
    }

    public function failed(): void
    {
        app(OrganizationReportFiles::class)->fail($this->exportId);
    }
}
