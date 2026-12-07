<?php

namespace Tests\Unit;

use App\Services\BroadcastService;
use PHPUnit\Framework\TestCase;

class BroadcastCampaignStatusTest extends TestCase
{
    public function test_empty_campaign_is_not_finalized(): void
    {
        $this->assertNull(BroadcastService::terminalStatus(0, 0));
    }

    public function test_campaign_with_no_failures_completes(): void
    {
        $this->assertSame('completed', BroadcastService::terminalStatus(4, 0));
    }

    public function test_campaign_with_mixed_results_completes_with_failures(): void
    {
        $this->assertSame('completed_with_failures', BroadcastService::terminalStatus(4, 1));
    }

    public function test_campaign_with_only_failures_fails(): void
    {
        $this->assertSame('failed', BroadcastService::terminalStatus(4, 4));
    }
}
