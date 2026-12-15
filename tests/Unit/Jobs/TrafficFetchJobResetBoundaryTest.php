<?php

namespace Tests\Unit\Jobs;

use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TrafficFetchJobResetBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $planAttrs = []): User
    {
        $user = new User();
        $user->forceFill([
            'email' => 'tfb-' . Helper::guid() . '@example.com',
            'password' => password_hash('p', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'created_at' => time(),
            'updated_at' => time(),
            'plans' => [array_merge([
                'plan_id' => 1, 'group_id' => 1, 'order_ids' => [],
                'transfer_enable' => 10_000_000_000, 'u' => 0, 'd' => 0,
                'expired_at' => null, 'last_reset_at' => null,
                'speed_limit' => null, 'device_limit' => null, 'sort_order' => 0,
                'created_at' => time(), 'updated_at' => time(),
            ], $planAttrs)],
        ]);
        $user->save();
        return $user;
    }

    public function test_report_before_reset_is_not_charged_to_new_cycle(): void
    {
        $resetAt = time();
        $user = $this->makeUser(['last_reset_at' => $resetAt]);
        Redis::shouldReceive('sadd')->never();
        (new TrafficFetchJob(['rate' => 1.0, 'id' => 1], [(string) $user->id => [1000, 2000]], 'vmess', time(), $resetAt - 300))->handle();
        $entry = $user->refresh()->getPlanEntry(1);
        $this->assertSame(0, $entry->u);
        $this->assertSame(0, $entry->d);
    }

    public function test_report_after_reset_is_applied(): void
    {
        $resetAt = time();
        $user = $this->makeUser(['last_reset_at' => $resetAt]);
        Redis::shouldReceive('sadd')->once()->andReturn(true);
        (new TrafficFetchJob(['rate' => 1.0, 'id' => 1], [(string) $user->id => [1000, 2000]], 'vmess', time(), $resetAt + 30))->handle();
        $entry = $user->refresh()->getPlanEntry(1);
        $this->assertSame(1000, $entry->u);
        $this->assertSame(2000, $entry->d);
    }

    public function test_user_without_reset_history_is_never_skipped(): void
    {
        $user = $this->makeUser();
        Redis::shouldReceive('sadd')->once()->andReturn(true);
        (new TrafficFetchJob(['rate' => 1.0, 'id' => 1], [(string) $user->id => [500, 700]], 'vmess', time(), time() - 86_400))->handle();
        $entry = $user->refresh()->getPlanEntry(1);
        $this->assertSame(500, $entry->u);
        $this->assertSame(700, $entry->d);
    }

    public function test_non_positive_rate_falls_back_to_one(): void
    {
        $user = $this->makeUser();
        Redis::shouldReceive('sadd')->once()->andReturn(true);
        (new TrafficFetchJob(['rate' => 0, 'id' => 1], [(string) $user->id => [1000, 2000]], 'vmess', time()))->handle();
        $entry = $user->refresh()->getPlanEntry(1);
        $this->assertSame(1000, $entry->u);
        $this->assertSame(2000, $entry->d);
    }
}
