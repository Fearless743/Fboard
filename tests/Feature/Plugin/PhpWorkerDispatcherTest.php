<?php

namespace Tests\Feature\Plugin;

use App\Services\Plugin\PhpWorkerDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhpWorkerDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_ping_returns_pong(): void
    {
        $result = (new PhpWorkerDispatcher())->dispatch(null, 'ping', [], []);

        $this->assertSame('pong', $result);
    }

    public function test_unknown_method_throws_invalid_argument_exception(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown method: __unknown__');

        (new PhpWorkerDispatcher())->dispatch(null, '__unknown__', [], []);
    }

    public function test_payment_pay_with_nonexistent_code_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('payment plugin not found or not enabled: nonexistent_plugin');

        (new PhpWorkerDispatcher())->dispatch('nonexistent_plugin', 'payment.pay', [], []);
    }
}
