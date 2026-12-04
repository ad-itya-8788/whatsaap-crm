<?php

// Pure unit test for the Meta template status mapping used by template webhooks.

namespace Tests\Unit;

use App\Services\TemplateLifecycleService;
use PHPUnit\Framework\TestCase;

class TemplateLifecycleStatusTest extends TestCase
{
    public function test_maps_meta_statuses_to_crm_statuses(): void
    {
        $this->assertSame('PENDING', TemplateLifecycleService::status('PENDING_REVIEW'));
        $this->assertSame('APPROVED', TemplateLifecycleService::status('REINSTATED'));
        $this->assertSame('APPROVED', TemplateLifecycleService::status('approved'));
        $this->assertSame('PENDING_DELETION', TemplateLifecycleService::status('DELETED'));
        $this->assertNull(TemplateLifecycleService::status('SOMETHING_ELSE'));
    }
}
