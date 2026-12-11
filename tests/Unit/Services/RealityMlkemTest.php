<?php

namespace Tests\Unit\Services;

use App\Services\ServerService;
use PHPUnit\Framework\TestCase;

class RealityMlkemTest extends TestCase
{
    public function test_manual_true_wins(): void
    {
        $this->assertTrue(ServerService::decideRealityMlkem(2, true, 'v1.2.0'));
    }

    public function test_manual_false_wins_even_on_new_version(): void
    {
        $this->assertFalse(ServerService::decideRealityMlkem(2, false, 'v1.3.3'));
    }

    public function test_auto_new_version_emits(): void
    {
        $this->assertTrue(ServerService::decideRealityMlkem(2, null, 'v1.3.0'));
        $this->assertTrue(ServerService::decideRealityMlkem(2, null, 'v1.3.3'));
    }

    public function test_auto_old_version_does_not_emit(): void
    {
        $this->assertFalse(ServerService::decideRealityMlkem(2, null, 'v1.2.0'));
        $this->assertFalse(ServerService::decideRealityMlkem(2, null, 'v1.1.0'));
    }

    public function test_unknown_version_is_conservative(): void
    {
        $this->assertFalse(ServerService::decideRealityMlkem(2, null, ''));
        $this->assertFalse(ServerService::decideRealityMlkem(2, null, 'dev'));
        $this->assertFalse(ServerService::decideRealityMlkem(2, null, 'sekai'));
    }

    public function test_non_reality_node_never_emits(): void
    {
        $this->assertFalse(ServerService::decideRealityMlkem(1, null, 'v1.3.3'));
        $this->assertFalse(ServerService::decideRealityMlkem(0, null, 'v1.3.3'));
    }

    public function test_manual_true_on_non_reality_still_emits(): void
    {
        // 手动开关最高优先级：即便 tls != 2 也尊重用户显式设置
        $this->assertTrue(ServerService::decideRealityMlkem(1, true, 'v1.3.3'));
    }
}
